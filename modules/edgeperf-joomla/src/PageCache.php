<?php

declare(strict_types=1);

namespace EdgePerf\Joomla;

use EdgePerf\Log;
use EdgePerf\PendingPurges;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;

/**
 * Joomla's own page cache (System - Page Cache, cache group "page"). A page's entry is keyed by
 * md5(serialize([...parts from onPageCacheGetKey, full URL])); purgeUrl() removes the entry for the
 * plain URL, which is exact unless another plugin adds key parts (then the entry simply expires,
 * 15 minutes by default). purgeAll() clears the group, at most once per THROTTLE unless forced.
 * A purge the throttle holds back is queued (PendingPurges) and run by runPending() on the first
 * beacon request after the window: Joomla has no cron we can rely on.
 */
final class PageCache
{
    private const THROTTLE = 600;

    public function __construct(
        private readonly Store $store,
        private readonly CacheControllerFactoryInterface $factory,
        private readonly bool $enabled,
    ) {}

    public function purgeUrl(string $url, bool $force = false): void
    {
        if (!$this->enabled) {
            return;
        }
        $since = $this->recordPurge($url, $force);
        if ($since !== null) {
            $this->defer($this->pending()->withItem($url, $since + self::THROTTLE), 'pages');

            return;
        }
        $this->controller()->remove(md5(serialize([$url])), 'page');
        Log::event('cache.purged', ['scope' => 'pages', 'count' => 1, 'plugins' => ['Joomla Page Cache']]);
    }

    public function purgeAll(bool $force = false): void
    {
        if (!$this->enabled) {
            return;
        }
        $last = (int) $this->store->get('purged_at');
        if (!$force && time() - $last < self::THROTTLE) {
            $this->defer($this->pending()->withAll($last + self::THROTTLE), 'all');

            return;
        }
        $this->store->put('purged_at', (string) time());
        $this->controller()->clean('page');
        Log::event('cache.purged', ['scope' => 'all', 'plugins' => ['Joomla Page Cache']]);
    }

    /** Run the queued purges once they are due. A queued purge-all covers the queued pages. */
    public function runPending(): void
    {
        if (!$this->enabled) {
            return;
        }
        $pending = $this->pending();
        if (!$pending->isDue(time())) {
            return;
        }
        $this->store->delete('pending_purges');
        if ($pending->all) {
            $this->purgeAll(true);

            return;
        }
        foreach ($pending->items as $url) {
            $this->purgeUrl($url, true);
        }
    }

    /**
     * One purge per page per THROTTLE: reports alternating a page's LCP cannot keep it uncached.
     * Returns null when the purge may run now (and records it), else when the page was last purged.
     */
    private function recordPurge(string $url, bool $force): ?int
    {
        $now = time();
        $recent = json_decode($this->store->get('purged_pages') ?? '{}', true);
        $recent = array_filter(is_array($recent) ? $recent : [], static fn(mixed $t): bool => is_int($t) && $now - $t < self::THROTTLE);
        $key = md5($url);
        if (!$force && isset($recent[$key])) {
            return $recent[$key];
        }
        $recent[$key] = $now;
        $this->store->put('purged_pages', (string) json_encode(array_slice($recent, -200, null, true)));

        return null;
    }

    private function pending(): PendingPurges
    {
        return PendingPurges::fromJson($this->store->get('pending_purges'));
    }

    private function defer(PendingPurges $pending, string $scope): void
    {
        $this->store->put('pending_purges', $pending->toJson());
        Log::event('cache.purge_deferred', ['scope' => $scope, 'count' => 1, 'queued' => $pending->all ? 'all' : count($pending->items), 'due' => $pending->due]);
    }

    private function controller(): \Joomla\CMS\Cache\CacheController
    {
        return $this->factory->createCacheController('output', ['defaultgroup' => 'page']);
    }
}
