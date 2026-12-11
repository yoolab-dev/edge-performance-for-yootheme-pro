<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Log;

/**
 * Page-cache plugins: purge pages whose learned hints changed, and keep their optimisers off our scripts.
 * APIs checked against LiteSpeed Cache 7.9.5 and WP Rocket 3.24.4 sources and FlyingPress developer docs.
 */
final class CachePlugins
{
    /** wp-cron hook that runs a purge-all skipped by the throttle. */
    public const PURGE_HOOK = 'edgeperf_purge_all';

    /** A forged or noisy report can force at most one full purge per window. */
    private const THROTTLE = 600;

    private const LAST_PURGE = 'edgeperf_purged_at';

    public function register(): void
    {
        add_action(self::PURGE_HOOK, fn() => $this->purgeAll(true));
        // WP Rocket matches delay-JS exclusions against the whole tag; our scripts carry data-edgeperf.
        add_filter('rocket_delay_js_exclusions', static fn(mixed $p): array => [...(is_array($p) ? $p : []), 'data-edgeperf']);
    }

    /** @return list<string> */
    public static function detected(): array
    {
        $out = [];
        if (defined('LSCWP_V')) {
            $out[] = 'LiteSpeed Cache';
        }
        if (defined('FLYING_PRESS_VERSION')) {
            $out[] = 'FlyingPress';
        }
        if (defined('WP_ROCKET_VERSION')) {
            $out[] = 'WP Rocket';
        }

        return $out;
    }

    /** @param list<string> $paths URL paths as the browser reported them (location.pathname) */
    public function purgePaths(array $paths): void
    {
        $plugins = self::detected();
        if ($plugins === [] || $paths === []) {
            return;
        }
        // One purge per page per THROTTLE: reports alternating a page's LCP cannot keep it uncached.
        $paths = array_values(array_filter($paths, static function (string $path): bool {
            $key = 'edgeperf_pp_' . md5($path);
            if (get_transient($key) !== false) {
                return false;
            }
            set_transient($key, 1, self::THROTTLE);

            return true;
        }));
        if ($paths === []) {
            return;
        }
        $origin = self::origin();
        $urls = array_map(static fn(string $path): string => $origin . $path, $paths);
        if (defined('LSCWP_V')) {
            foreach ($urls as $url) {
                do_action('litespeed_purge_url', $url);
            }
        }
        self::call(['FlyingPress\Purge', 'purge_urls'], $urls);
        self::call('rocket_clean_files', $urls);
        Log::event('cache.purged', ['scope' => 'pages', 'count' => count($urls), 'plugins' => $plugins]);
    }

    /** $force skips the throttle: admin actions, and the deferred run of a throttled purge. */
    public function purgeAll(bool $force = false): void
    {
        $plugins = self::detected();
        if ($plugins === []) {
            return;
        }
        $last = (int) get_transient(self::LAST_PURGE);
        if (!$force && $last > 0 && time() - $last < self::THROTTLE) {
            if (wp_next_scheduled(self::PURGE_HOOK) === false) {
                wp_schedule_single_event($last + self::THROTTLE, self::PURGE_HOOK);
            }

            return;
        }
        set_transient(self::LAST_PURGE, time(), self::THROTTLE);
        if (defined('LSCWP_V')) {
            do_action('litespeed_purge_all');
        }
        self::call(['FlyingPress\Purge', 'purge_pages']);
        self::call('rocket_clean_domain');
        Log::event('cache.purged', ['scope' => 'all', 'plugins' => $plugins]);
    }

    /** Scheme, host and port of the site: beacon paths already include any subdirectory. */
    private static function origin(): string
    {
        $home = (array) parse_url(home_url());
        $port = isset($home['port']) ? ':' . $home['port'] : '';

        return ($home['scheme'] ?? 'https') . '://' . ($home['host'] ?? '') . $port;
    }

    /** Calls an optional plugin API only when it exists (the plugins are not dependencies). */
    private static function call(mixed $callback, mixed ...$args): void
    {
        if (is_callable($callback)) {
            $callback(...$args);
        }
    }
}
