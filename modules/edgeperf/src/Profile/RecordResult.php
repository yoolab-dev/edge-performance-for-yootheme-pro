<?php

declare(strict_types=1);

namespace EdgePerf\Profile;

/** Outcome of one beacon report, and which cached pages it made stale. */
final class RecordResult
{
    /** @param 'stored'|'unchanged'|'over budget' $status */
    public function __construct(
        public readonly string $status,
        public readonly bool $purgeAll = false,
        public readonly ?string $purgePath = null,
    ) {}
}
