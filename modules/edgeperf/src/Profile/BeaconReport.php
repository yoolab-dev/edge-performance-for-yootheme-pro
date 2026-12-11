<?php

declare(strict_types=1);

namespace EdgePerf\Profile;

/**
 * One visitor measurement, validated strictly: the endpoint is public, so nothing unexpected is stored.
 * Carries no user data — only a page path, a viewport class and what the browser measured.
 */
final class BeaconReport
{
    public const VIEWPORTS = ['m', 'd'];

    /** Image file names the LCP may reference ('' = the LCP was not an image). */
    private const FILE = '/^[A-Za-z0-9._-]{1,150}\.(?:avif|webp|jpe?g|png|gif|svg)$/';

    private function __construct(
        public readonly string $path,
        public readonly string $viewport,
        public readonly ?string $lcp,
        public readonly ?int $offset,
    ) {}

    /** @throws InvalidReport */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || ($data['v'] ?? null) !== 1) {
            throw new InvalidReport('unsupported payload');
        }
        $path = $data['path'] ?? null;
        if (!is_string($path) || !str_starts_with($path, '/') || strlen($path) > 200 || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $path)) {
            throw new InvalidReport('invalid path');
        }
        $viewport = $data['vc'] ?? null;
        if (!in_array($viewport, self::VIEWPORTS, true)) {
            throw new InvalidReport('invalid viewport class');
        }
        $lcp = $data['lcp'] ?? null;
        if ($lcp !== null && (!is_string($lcp) || ($lcp !== '' && !preg_match(self::FILE, $lcp)))) {
            throw new InvalidReport('invalid lcp');
        }
        $offset = $data['off'] ?? null;
        if ($offset !== null && (!is_int($offset) || $offset < 0 || $offset > 400)) {
            throw new InvalidReport('invalid offset');
        }
        if ($lcp === null && $offset === null) {
            throw new InvalidReport('empty report');
        }

        return new self($path, $viewport, $lcp, $offset);
    }
}
