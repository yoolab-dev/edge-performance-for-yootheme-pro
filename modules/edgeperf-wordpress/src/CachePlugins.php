<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Log;
use EdgePerf\PendingPurges;

/**
 * Page-cache plugins: purge pages whose learned hints changed, and keep their optimisers off our scripts.
 * APIs checked against LiteSpeed Cache 7.9.5 and WP Rocket 3.24.4 sources and FlyingPress developer docs.
 */
final class CachePlugins
{
    /** wp-cron hook that runs the purges the throttle held back (see PendingPurges). */
    public const PENDING_HOOK = 'edgeperf_purge_pending';

    /** 0.1.0 scheduled a held-back purge-all under this hook; still handled so none is lost on update. */
    public const LEGACY_HOOK = 'edgeperf_purge_all';

    public const PENDING_OPTION = 'edgeperf_purge_pending';

    /** A forged or noisy report can force at most one full purge per window. */
    private const THROTTLE = 600;

    private const LAST_PURGE = 'edgeperf_purged_at';

    public function register(): void
    {
        add_action(self::PENDING_HOOK, fn() => $this->runPending());
        add_action(self::LEGACY_HOOK, fn() => $this->purgeAll(true));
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

    /**
     * @param list<string> $paths URL paths as the browser reported them (location.pathname)
     * @param bool $force skips the throttle: the deferred run of held-back purges
     */
    public function purgePaths(array $paths, bool $force = false): void
    {
        $plugins = self::detected();
        if ($plugins === [] || $paths === []) {
            return;
        }
        // One purge per page per THROTTLE: reports alternating a page's LCP cannot keep it uncached.
        // A page purged inside the window is queued and purged once the window ends.
        $now = time();
        $purgeNow = [];
        $pending = null;
        foreach ($paths as $path) {
            $key = 'edgeperf_pp_' . md5($path);
            $since = get_transient($key);
            if (!$force && $since !== false) {
                $pending = ($pending ?? $this->pending())->withItem($path, (int) $since + self::THROTTLE);
                continue;
            }
            set_transient($key, $now, self::THROTTLE);
            $purgeNow[] = $path;
        }
        if ($pending !== null) {
            $this->defer($pending, 'pages', count($paths) - count($purgeNow));
        }
        $paths = $purgeNow;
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
            $this->defer($this->pending()->withAll($last + self::THROTTLE), 'all', 1);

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

    /** wp-cron: run what the throttle held back. A queued purge-all covers the queued pages. */
    public function runPending(): void
    {
        $pending = $this->pending();
        if (!$pending->isDue(time())) {
            if (!$pending->isEmpty()) {
                wp_schedule_single_event($pending->due, self::PENDING_HOOK); // ran early: book the real time
            }

            return;
        }
        delete_option(self::PENDING_OPTION);
        if ($pending->all) {
            $this->purgeAll(true);
        } elseif ($pending->items !== []) {
            $this->purgePaths($pending->items, true);
        }
    }

    private function pending(): PendingPurges
    {
        $raw = get_option(self::PENDING_OPTION, '');

        return PendingPurges::fromJson(is_string($raw) ? $raw : null);
    }

    /** Store the queue and make sure one wp-cron run is booked for its due time. */
    private function defer(PendingPurges $pending, string $scope, int $count): void
    {
        update_option(self::PENDING_OPTION, $pending->toJson(), false);
        $booked = wp_next_scheduled(self::PENDING_HOOK);
        if ($booked !== $pending->due) {
            wp_clear_scheduled_hook(self::PENDING_HOOK);
            wp_schedule_single_event($pending->due, self::PENDING_HOOK);
        }
        Log::event('cache.purge_deferred', ['scope' => $scope, 'count' => $count, 'queued' => $pending->all ? 'all' : count($pending->items), 'due' => $pending->due]);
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
