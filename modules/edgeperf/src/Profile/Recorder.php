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
     * @return 'stored'|'unchanged'|'over budget'
     *
     * @throws InvalidReport
     */
    public function record(mixed $payload, int $now): string
    {
        $report = BeaconReport::fromArray($payload);
        if (!$this->budget->take()) {
            return 'over budget';
        }
        $profile = $this->store->load();
        if (!$profile->record($report, $now)) {
            return 'unchanged';
        }
        $this->store->save($profile);

        return 'stored';
    }
}
