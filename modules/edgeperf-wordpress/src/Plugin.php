<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Optimizer;
use EdgePerf\Profile\InvalidReport;
use EdgePerf\Profile\Recorder;
use EdgePerf\Settings;

/** WordPress wiring: output buffer on front-end pages, the beacon REST route, settings via filter. */
final class Plugin
{
    public const REST_NAMESPACE = 'edgeperf/v1';

    /** Larger bodies are rejected before parsing; a real report is ~150 bytes. */
    private const MAX_BODY = 2048;

    public function __construct(
        private readonly OptionStore $store = new OptionStore(),
    ) {}

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_action('template_redirect', [$this, 'startBuffer'], PHP_INT_MAX);
    }

    public function settings(): Settings
    {
        /**
         * Filters the feature switches: defer, lcp, beacon (bool, default true), font_preload (default false).
         *
         * @param array<string, bool> $values
         */
        $values = apply_filters('edgeperf_settings', []);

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
                $this->cssReader(),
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
        $body = $request->get_body();
        if (strlen($body) > self::MAX_BODY) {
            return new \WP_REST_Response(null, 413);
        }
        try {
            $result = (new Recorder($this->store, new TransientBudget()))->record(json_decode($body, true), time());
        } catch (InvalidReport $e) {
            return new \WP_REST_Response(['error' => $e->getMessage()], 400);
        }
        if ($result === 'stored') {
            Log::event('profile.updated', []);
        }

        return new \WP_REST_Response(null, $result === 'over budget' ? 429 : 204);
    }

    private function eligible(): bool
    {
        return !is_admin() && !wp_doing_ajax() && !wp_is_json_request() && !is_feed() && !is_robots()
            && !is_customize_preview() && !(defined('REST_REQUEST') && REST_REQUEST)
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
    }

    /** Reads a stylesheet by URL path, only inside the WordPress root and only *.css (font preload). */
    private function cssReader(): \Closure
    {
        return static function (string $urlPath): ?string {
            $root = realpath(ABSPATH);
            $file = realpath(rtrim(ABSPATH, '/') . '/' . ltrim($urlPath, '/'));
            if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !str_ends_with($file, '.css')) {
                return null;
            }
            $css = file_get_contents($file);

            return $css === false ? null : $css;
        };
    }
}
