<?php

declare(strict_types=1);

namespace EdgePerf\Profile;

/** Caps stored reports per time window site-wide, without tracking who sent them. */
interface WriteBudget
{
    /** Takes one unit; false when the window's budget is spent. */
    public function take(): bool;
}
