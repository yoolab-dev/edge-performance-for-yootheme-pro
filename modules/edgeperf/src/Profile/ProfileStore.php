<?php

declare(strict_types=1);

namespace EdgePerf\Profile;

interface ProfileStore
{
    public function load(): Profile;

    public function save(Profile $profile): void;
}
