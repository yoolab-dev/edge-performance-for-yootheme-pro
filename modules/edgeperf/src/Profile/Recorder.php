<?php

declare(strict_types=1);

namespace EdgePerf\Profile;

/** Validates a beacon payload and stores it, within a site-wide write budget. */
final class Recorder
{
    public function __construct(
        private readonly ProfileStore $store,
        private readonly WriteBudget $budget,
    ) {}

    /**
     * Cached pages keep the HTML they were built with (hints, beacon needs), so the result says which of
     * them a stored report made stale: all pages (offsets, fonts) or only the reported one (its LCP).
     *
     * @throws InvalidReport
     */
    public function record(mixed $payload, int $now): RecordResult
    {
        $report = BeaconReport::fromArray($payload);
        if (!$this->budget->take()) {
            return new RecordResult('over budget');
        }
        $profile = $this->store->load();
        $site = $profile->siteFingerprint();
        $page = $profile->pageFingerprint($report->path);
        if (!$profile->record($report, $now)) {
            return new RecordResult('unchanged');
        }
        $this->store->save($profile);
        $purgeAll = $profile->siteFingerprint() !== $site;

        return new RecordResult(
            'stored',
            $purgeAll,
            !$purgeAll && $profile->pageFingerprint($report->path) !== $page ? $report->path : null,
        );
    }
}
