<?php

declare(strict_types=1);

namespace EdgePerf\Joomla;

use EdgePerf\BeaconEndpoint;
use EdgePerf\Log;
use EdgePerf\Optimizer;
use EdgePerf\Profile\Recorder;
use EdgePerf\Settings;
use EdgePerf\Stylesheets;
use Joomla\CMS\Uri\Uri;

/** Joomla glue: optimise a rendered page, take a beacon report, reset what was learned. */
final class Site
{
    /** Rewritten stylesheets, under the site root (public). */
    public const MEDIA = 'media/edgeperf';

    public function __construct(
        private readonly Store $store,
        private readonly PageCache $cache,
    ) {}

    public function render(string $html, string $path, Settings $settings, string $endpoint): string
    {
        $base = rtrim(Uri::root(true), '/');
        $read = Stylesheets::reader(JPATH_ROOT);
        $optimizer = new Optimizer(
            $settings,
            (new DbProfileStore($this->store))->load(),
            $endpoint,
            // Stylesheet URLs carry the site's base path (subfolder installs); files live under JPATH_ROOT.
            static fn(string $urlPath): ?string => $read($base !== '' && str_starts_with($urlPath, $base . '/') ? substr($urlPath, strlen($base)) : $urlPath),
            Stylesheets::publisher(JPATH_ROOT . '/' . self::MEDIA, $base . '/' . self::MEDIA),
        );

        return $optimizer->process($html, $path, time());
    }

    /** Returns the HTTP status for the beacon request. */
    public function beacon(string $body): int
    {
        $out = BeaconEndpoint::handle($body, new Recorder(new DbProfileStore($this->store), new DbBudget($this->store)), time());
        $result = $out['result'];
        if ($result?->purgeAll) {
            $this->cache->purgeAll();
        } elseif ($result?->purgePath !== null) {
            $this->cache->purgeUrl(Uri::getInstance()->toString(['scheme', 'host', 'port']) . $result->purgePath);
        }
        $this->cache->runPending();
        $this->housekeeping();

        return $out['status'];
    }

    public function reset(): void
    {
        $this->store->delete(DbProfileStore::NAME);
        Log::event('profile.reset', []);
        $this->cache->purgeAll(true);
    }

    public function profile(): \EdgePerf\Profile\Profile
    {
        return (new DbProfileStore($this->store))->load();
    }

    /** No cron needed: unused stylesheet copies are deleted at most once a day, on a beacon request. */
    private function housekeeping(): void
    {
        if (time() - (int) $this->store->get('cleaned_at') < 86400) {
            return;
        }
        $this->store->put('cleaned_at', (string) time());
        Stylesheets::cleanup(JPATH_ROOT . '/' . self::MEDIA, time());
    }
}
