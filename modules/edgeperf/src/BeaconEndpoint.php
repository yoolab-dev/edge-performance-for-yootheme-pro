<?php

declare(strict_types=1);

namespace EdgePerf;

use EdgePerf\Profile\InvalidReport;
use EdgePerf\Profile\RecordResult;
use EdgePerf\Profile\Recorder;

/** The beacon request, platform-neutral: raw body in, HTTP status (and what to purge) out. */
final class BeaconEndpoint
{
    /** Larger bodies are rejected before parsing; a report is ~150 bytes, ~2 KB with 16 font faces. */
    public const MAX_BODY = 4096;

    /** @return array{status: int, result: ?RecordResult, error: ?string} */
    public static function handle(string $body, Recorder $recorder, int $now): array
    {
        if (strlen($body) > self::MAX_BODY) {
            return ['status' => 413, 'result' => null, 'error' => 'too large'];
        }
        try {
            $result = $recorder->record(json_decode($body, true), $now);
        } catch (InvalidReport $e) {
            return ['status' => 400, 'result' => null, 'error' => $e->getMessage()];
        }
        if ($result->status === 'stored') {
            Log::event('profile.updated', ['purge' => $result->purgeAll ? 'all' : ($result->purgePath === null ? 'none' : 'page')]);
        }

        return ['status' => $result->status === 'over budget' ? 429 : 204, 'result' => $result, 'error' => null];
    }
}
