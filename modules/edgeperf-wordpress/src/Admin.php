<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Log;
use EdgePerf\Profile\BeaconReport;
use EdgePerf\Settings;

/** Settings → Edge Performance: feature switches, what has been learned, and a reset. */
final class Admin
{
    private const PAGE = 'edgeperf';

    private const SHOWN_PAGES = 50;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly OptionStore $profile,
        private readonly CachePlugins $cache,
        private readonly \Closure $effective,
    ) {}

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_options_page('Edge Performance', 'Edge Performance', 'manage_options', self::PAGE, [$this, 'render']);
        });
        add_action('admin_post_edgeperf_save', [$this, 'save']);
        add_action('admin_post_edgeperf_reset', [$this, 'reset']);
    }

    public function save(): void
    {
        $this->authorize('edgeperf_save');
        $posted = $_POST['edgeperf'] ?? [];
        $values = [];
        foreach (SettingsStore::KEYS as $key) {
            $values[$key] = is_array($posted) && isset($posted[$key]);
        }
        $this->settings->save($values);
        Log::event('settings.saved', $values);
        $this->cache->purgeAll(true);
        $this->back('saved');
    }

    public function reset(): void
    {
        $this->authorize('edgeperf_reset');
        delete_option(OptionStore::OPTION);
        Log::event('profile.reset', []);
        $this->cache->purgeAll(true);
        $this->back('reset');
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        /** @var Settings $s */
        $s = ($this->effective)();
        $p = $this->profile->load();
        $switches = [
            'defer' => [$s->defer, 'Defer UIkit and theme scripts', 'Pages render before UIkit runs; the layout is pre-initialised on the server so nothing jumps. Pages using a sticky header offset wait until the offset has been measured.'],
            'lcp' => [$s->lcp, 'Prioritise the largest image', 'The measured LCP image loads first and eagerly; images below it load lazily.'],
            'beacon' => [$s->beacon, 'Learn from visits', 'A small inline script measures the LCP image, header offset and font metrics, once per page and session, and reports them anonymously.'],
            'font_fallback' => [$s->fontFallback, 'Size-matched fallback fonts', 'While web fonts load, text uses Arial scaled to the same size, so the swap moves nothing. Serves a copy of theme.css from uploads/edgeperf.'],
            'font_preload' => [$s->fontPreload, 'Preload fonts', 'Helps some sites and slows others (it competes with the LCP image). Measure before enabling.'],
            'hold_paint' => [$s->holdPaint, 'Wait for the first section', 'The browser paints only once the first section has fully arrived, so galleries do not resize while loading. The first paint comes slightly later, more so on slow connections. Measure before enabling.'],
        ];
        $flag = $_GET['edgeperf'] ?? '';
        $notice = ['saved' => 'Settings saved.', 'reset' => 'Learned data cleared; pages will be measured again.'][is_string($flag) ? $flag : ''] ?? null;
        $plugins = CachePlugins::detected();

        echo '<div class="wrap"><h1>Edge Performance</h1>';
        if ($notice !== null) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($notice) . '</p></div>';
        }
        if (has_filter('edgeperf_settings')) {
            echo '<div class="notice notice-info"><p>' . esc_html('The edgeperf_settings filter is active: the switches below show the effective values, and the filter wins over what you save here.') . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="edgeperf_save">';
        wp_nonce_field('edgeperf_save');
        echo '<table class="form-table" role="presentation">';
        foreach ($switches as $key => [$on, $label, $help]) {
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td><label><input type="checkbox" name="edgeperf[' . esc_attr($key) . ']" value="1"'
                . ($on ? ' checked' : '') . '> ' . esc_html('Enabled') . '</label><p class="description">' . esc_html($help) . '</p></td></tr>';
        }
        echo '</table>';
        submit_button('Save changes');
        echo '</form>';

        echo '<h2>' . esc_html('Page cache') . '</h2><p>';
        echo esc_html($plugins === []
            ? 'No supported cache plugin detected (LiteSpeed Cache, FlyingPress, WP Rocket). Pages are optimised as they are served.'
            : 'Detected: ' . implode(', ', $plugins) . '. Cached pages are purged when what was learned for them changes, and when you save or reset here.');
        echo '</p>';
        if (in_array('FlyingPress', $plugins, true)) {
            echo '<p>' . esc_html('FlyingPress: add the keyword "edgeperf" to Delay JavaScript exclusions, and the LCP image file names below to lazy-load exclusions (FlyingPress offers no API for either).') . '</p>';
        }

        echo '<h2>' . esc_html('Learned') . '</h2><table class="widefat striped" style="max-width:60em"><tbody>';
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $offset = $p->offset($vc);
            echo '<tr><td>' . esc_html('Header offset, ' . ($vc === 'm' ? 'mobile' : 'desktop')) . '</td><td>' . esc_html($offset === null ? 'not measured' : $offset . ' px') . '</td></tr>';
        }
        foreach ($p->fonts() as $f) {
            echo '<tr><td>' . esc_html('Font ' . $f['family'] . ' ' . $f['weight'] . ' ' . $f['style']) . '</td><td>'
                . esc_html(sprintf('size %.1f%%, ascent %.1f%%, descent %.1f%%', $f['size'], $f['ascent'], $f['descent'])) . '</td></tr>';
        }
        echo '</tbody></table>';

        $pages = $p->pages();
        echo '<h3>' . esc_html(sprintf('Pages (%d)', count($pages))) . '</h3>';
        if ($pages !== []) {
            echo '<table class="widefat striped" style="max-width:60em"><thead><tr><th>' . esc_html('Path') . '</th><th>' . esc_html('LCP image, mobile')
                . '</th><th>' . esc_html('LCP image, desktop') . '</th><th>' . esc_html('Measured') . '</th></tr></thead><tbody>';
            foreach (array_slice($pages, 0, self::SHOWN_PAGES, true) as $path => $entries) {
                $cell = static fn(?array $e): string => $e === null ? '—' : ($e['lcp'] === '' ? 'not an image' : $e['lcp']);
                $t = max([0, ...array_column($entries, 't')]);
                echo '<tr><td>' . esc_html((string) $path) . '</td><td>' . esc_html($cell($entries['m'] ?? null)) . '</td><td>'
                    . esc_html($cell($entries['d'] ?? null)) . '</td><td>' . esc_html(gmdate('Y-m-d', $t)) . '</td></tr>';
            }
            echo '</tbody></table>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'' . esc_js('Clear everything learned? Pages fall back to safe defaults until measured again.') . '\')">'
            . '<input type="hidden" name="action" value="edgeperf_reset">';
        wp_nonce_field('edgeperf_reset');
        submit_button('Reset learned data', 'secondary');
        echo '</form></div>';
    }

    private function authorize(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Forbidden', '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private function back(string $notice): never
    {
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE . '&edgeperf=' . $notice));
        exit;
    }
}
