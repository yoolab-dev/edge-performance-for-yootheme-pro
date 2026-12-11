<?php

declare(strict_types=1);

namespace EdgePerf\Joomla;

use EdgePerf\Log;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;

/**
 * Joomla's own page cache (System - Page Cache, cache group "page"). A page's entry is keyed by
 * md5(serialize([...parts from onPageCacheGetKey, full URL])); purgeUrl() removes the entry for the
 * plain URL, which is exact unless another plugin adds key parts (then the entry simply expires,
 * 15 minutes by default). purgeAll() clears the group, at most once per THROTTLE unless forced.
 */
final class PageCache
{
    private const THROTTLE = 600;

    public function __construct(
        private readonly Store $store,
        private readonly CacheControllerFactoryInterface $factory,
        private readonly bool $enabled,
    ) {}

    public function purgeUrl(string $url): void
    {
        if (!$this->enabled) {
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
            return; // the next stored change after the window purges; entries also expire on their own
        }
        $this->store->put('purged_at', (string) time());
        $this->controller()->clean('page');
        Log::event('cache.purged', ['scope' => 'all', 'plugins' => ['Joomla Page Cache']]);
    }

    private function controller(): \Joomla\CMS\Cache\CacheController
    {
        return $this->factory->createCacheController('output', ['defaultgroup' => 'page']);
    }
}
