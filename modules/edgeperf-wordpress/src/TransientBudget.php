<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Profile\WriteBudget;

/**
 * At most LIMIT stored reports per minute, site-wide. Not atomic under concurrency, which only lets a
 * few extra writes through; it bounds abuse without storing anything about the sender.
 */
final class TransientBudget implements WriteBudget
{
    public const LIMIT = 60;

    public function take(): bool
    {
        $key = 'edgeperf_budget_' . intdiv(time(), 60);
        $used = (int) get_transient($key);
        if ($used >= self::LIMIT) {
            return false;
        }
        set_transient($key, $used + 1, 120);

        return true;
    }
}
