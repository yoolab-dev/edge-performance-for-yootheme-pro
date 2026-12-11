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
        /** @var list<array{family: string, weight: string, style: string, size: float, ascent: float, descent: float}> */
        public readonly array $fonts = [],
    ) {}

    /** @throws InvalidReport */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || ($data['v'] ?? null) !== 1) {
            throw new InvalidReport('unsupported payload');
        }
        $path = $data['path'] ?? null;
        // A plain URL path: it becomes a cache-purge target, so no dot segments, empty segments, query,
        // fragment, or encoded dot/slash/backslash (a purge API may map it onto a directory). Other
        // %XX escapes stay: browsers send non-ASCII slugs that way.
        if (!is_string($path) || !str_starts_with($path, '/') || strlen($path) > 200 || preg_match('/[\x00-\x20\x7f"<>\\\\?#]/', $path)
            || str_contains($path, '//') || preg_match('#(?:^|/)\.\.?(?:/|$)#', $path) || preg_match('/%(?![0-9A-Fa-f]{2})|%2[EeFf]|%5[Cc]/', $path)) {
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
        $fonts = self::fonts($data['fonts'] ?? []);
        if ($lcp === null && $offset === null && $fonts === []) {
            throw new InvalidReport('empty report');
        }

        return new self($path, $viewport, $lcp, $offset, $fonts);
    }

    /**
     * Web-font metrics relative to Arial, measured with canvas (see FontFallback). Family names are
     * restricted to a safe character set; they are later matched against theme.css's own @font-face list.
     *
     * @return list<array{family: string, weight: string, style: string, size: float, ascent: float, descent: float}>
     */
    private static function fonts(mixed $fonts): array
    {
        if (!is_array($fonts) || count($fonts) > 16 || !array_is_list($fonts)) {
            throw new InvalidReport('invalid fonts');
        }
        $out = [];
        foreach ($fonts as $f) {
            $ok = is_array($f)
                && is_string($f['f'] ?? null) && preg_match('/^[A-Za-z0-9 _-]{1,60}$/', $f['f'])
                && is_string($f['w'] ?? null) && preg_match('/^[1-9]00$/', $f['w'])
                && in_array($f['s'] ?? null, ['normal', 'italic'], true)
                && self::between($f['sa'] ?? null, 50, 150) && self::between($f['a'] ?? null, 60, 180) && self::between($f['d'] ?? null, 5, 70);
            if (!$ok) {
                throw new InvalidReport('invalid font entry');
            }
            $out[] = ['family' => $f['f'], 'weight' => $f['w'], 'style' => $f['s'], 'size' => (float) $f['sa'], 'ascent' => (float) $f['a'], 'descent' => (float) $f['d']];
        }

        return $out;
    }

    private static function between(mixed $value, int $min, int $max): bool
    {
        return (is_int($value) || is_float($value)) && $value >= $min && $value <= $max;
    }
}
