<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

/** Feature switches saved from the admin screen; small, so autoloaded. */
final class SettingsStore
{
    public const OPTION = 'edgeperf_settings';

    /** Admin form field → Settings::fromArray key. */
    public const KEYS = ['defer', 'lcp', 'beacon', 'font_fallback', 'font_preload', 'hold_paint'];

    /** @return array<string, bool> */
    public function load(): array
    {
        $saved = get_option(self::OPTION, []);
        $out = [];
        foreach (self::KEYS as $key) {
            if (is_array($saved) && is_bool($saved[$key] ?? null)) {
                $out[$key] = $saved[$key];
            }
        }

        return $out;
    }

    /** @param array<string, bool> $values */
    public function save(array $values): void
    {
        update_option(self::OPTION, array_intersect_key($values, array_flip(self::KEYS)), true);
    }
}
