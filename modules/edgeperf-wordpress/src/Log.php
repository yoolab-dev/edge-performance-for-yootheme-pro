<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

/** One structured line per event. Callers pass no request data (no IP, no user agent, no URL query). */
final class Log
{
    /** @param array<string, mixed> $fields */
    public static function event(string $event, array $fields): void
    {
        error_log('edgeperf ' . json_encode(['event' => $event] + $fields, JSON_UNESCAPED_SLASHES));
    }
}
