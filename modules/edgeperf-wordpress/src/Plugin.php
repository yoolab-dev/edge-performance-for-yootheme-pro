<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Log;
use EdgePerf\BeaconEndpoint;
use EdgePerf\Optimizer;
use EdgePerf\Profile\Recorder;
use EdgePerf\Settings;
use EdgePerf\Stylesheets;

/** WordPress wiring: output buffer on front-end pages, the beacon REST route, admin screen, cache plugins. */
final class Plugin
{
    public const REST_NAMESPACE = 'edgeperf/v1';

    public function __construct(
        private readonly OptionStore $store = new OptionStore(),
        private readonly SettingsStore $saved = new SettingsStore(),
        private readonly CachePlugins $cache = new CachePlugins(),
    ) {}

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_action('template_redirect', [$this, 'startBuffer'], PHP_INT_MAX);
        $this->cache->register();
        (new Housekeeping())->register();
        if (is_admin()) {
            (new Admin($this->saved, $this->store, $this->cache, $this->settings(...)))->register();
        }
    }

    public function settings(): Settings
    {
        /**
         * Filters the feature switches (saved from Settings → Edge Performance): defer, lcp, beacon,
         * font_fallback (bool, default true), font_preload and hold_paint (default false). The filter wins.
         *
         * @param array<string, bool> $values
         */
        $values = apply_filters('edgeperf_settings', $this->saved->load());

        return Settings::fromArray(is_array($values) ? $values : []);
    }

    public function startBuffer(): void
    {
        if (!$this->eligible()) {
            return;
        }
        ob_start(function (string $html): string {
            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            $optimizer = new Optimizer(
                $this->settings(),
                $this->store->load(),
                rest_url(self::REST_NAMESPACE . '/beacon'),
                // The theme's URL and directory differ when WordPress lives in a subfolder or wp-content moved.
                Stylesheets::reader(WP_CONTENT_DIR, (string) parse_url(content_url(), PHP_URL_PATH)),
                $this->cssPublisher(),
            );
            $out = $optimizer->process($html, $path === '' ? '/' : $path, time());
            if (defined('WP_DEBUG') && WP_DEBUG) {
                Log::event('page', $optimizer->report);
            }

            return $out;
        });
    }

    public function registerRoute(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/beacon', [
            'methods' => 'POST',
            'callback' => [$this, 'beacon'],
            // Public by design: pages are cached and visitors are anonymous. Input is validated strictly
            // (BeaconReport) and writes are capped site-wide (TransientBudget).
            'permission_callback' => '__return_true',
        ]);
    }

    public function beacon(\WP_REST_Request $request): \WP_REST_Response
    {
        $out = BeaconEndpoint::handle($request->get_body(), new Recorder($this->store, new TransientBudget()), time());
        $result = $out['result'];
        if ($result?->purgeAll) {
            $this->cache->purgeAll();
        } elseif ($result?->purgePath !== null) {
            $this->cache->purgePaths([$result->purgePath]);
        }

        return new \WP_REST_Response($out['error'] === null ? null : ['error' => $out['error']], $out['status']);
    }

    private function eligible(): bool
    {
        return !is_admin() && !wp_doing_ajax() && !wp_is_json_request() && !is_feed() && !is_robots()
            && !is_customize_preview() && !(defined('REST_REQUEST') && REST_REQUEST)
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
    }

    /** Rewritten stylesheets go to uploads/edgeperf (see Stylesheets). */
    private function cssPublisher(): ?\Closure
    {
        $uploads = wp_upload_dir(null, false);

        return $uploads['error'] !== false ? null : Stylesheets::publisher($uploads['basedir'] . '/edgeperf', $uploads['baseurl'] . '/edgeperf');
    }
}
