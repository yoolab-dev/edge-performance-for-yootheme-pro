<?php

declare(strict_types=1);

namespace EdgePerf;

/** Feature switches. M0 reads them from the platform (constants/filters); M1 adds an admin screen. */
final class Settings
{
    public function __construct(
        public readonly bool $defer = true,
        public readonly bool $lcp = true,
        public readonly bool $beacon = true,
        public readonly bool $fontPreload = false,
        public readonly bool $fontFallback = true,
        public readonly bool $holdPaint = false,
    ) {}

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $flag = static fn(string $key, bool $default): bool => is_bool($values[$key] ?? null) ? $values[$key] : $default;

        return new self($flag('defer', true), $flag('lcp', true), $flag('beacon', true), $flag('font_preload', false), $flag('font_fallback', true), $flag('hold_paint', false));
    }
}
