<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Profile\Profile;
use EdgePerf\Profile\ProfileStore;

/** The profile lives in one option, not autoloaded (typically ~150 KB for 1000 pages, at most ~0.5 MB). */
final class OptionStore implements ProfileStore
{
    public const OPTION = 'edgeperf_profile';

    public function load(): Profile
    {
        return Profile::fromArray(get_option(self::OPTION, []));
    }

    public function save(Profile $profile): void
    {
        update_option(self::OPTION, $profile->toArray(), false);
    }
}
