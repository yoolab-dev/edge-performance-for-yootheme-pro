<?php

declare(strict_types=1);

namespace EdgePerf\Joomla;

use EdgePerf\Profile\Profile;
use EdgePerf\Profile\ProfileStore;

/** The learned profile as one JSON row (up to ~150 KB for 1000 pages). */
final class DbProfileStore implements ProfileStore
{
    public const NAME = 'profile';

    public function __construct(private readonly Store $store) {}

    public function load(): Profile
    {
        $json = $this->store->get(self::NAME);

        return Profile::fromArray($json === null ? [] : json_decode($json, true));
    }

    public function save(Profile $profile): void
    {
        $this->store->put(self::NAME, (string) json_encode($profile->toArray(), JSON_UNESCAPED_SLASHES));
    }
}
