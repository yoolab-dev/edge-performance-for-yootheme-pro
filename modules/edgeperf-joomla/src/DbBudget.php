<?php

declare(strict_types=1);

namespace EdgePerf\Joomla;

use EdgePerf\Profile\WriteBudget;

/**
 * At most LIMIT stored reports per minute, site-wide (one row "minute:count"). Not atomic under
 * concurrency, which only lets a few extra writes through; nothing about the sender is stored.
 */
final class DbBudget implements WriteBudget
{
    public const LIMIT = 60;

    public function __construct(private readonly Store $store) {}

    public function take(): bool
    {
        $minute = intdiv(time(), 60);
        [$at, $used] = array_map('intval', explode(':', $this->store->get('budget') ?? '0:0') + [1 => '0']);
        $used = $at === $minute ? $used : 0;
        if ($used >= self::LIMIT) {
            return false;
        }
        $this->store->put('budget', $minute . ':' . ($used + 1));

        return true;
    }
}
