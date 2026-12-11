<?php

declare(strict_types=1);

namespace EdgePerf\Profile;

/**
 * What visitors' browsers taught the site: the header offset per viewport class (median of the last
 * reports) and, per URL path, the LCP image file name per viewport class. Serialisable to one option.
 */
final class Profile
{
    public const MAX_PAGES = 1000;

    public const OFFSET_SAMPLES = 5;

    /** Once a face has 3 samples, a new one further than this (percentage points) from the median is ignored. */
    public const FONT_TOLERANCE = 3.0;

    /** Entries older than this are measured again. */
    public const STALE_AFTER = 30 * 86400;

    /**
     * @param array<string, list<int>> $offsets viewport class → recent samples (newest last)
     * @param array<string, array<string, array{lcp: string, t: int}>> $pages path → viewport class → entry
     * @param array<string, array{samples: list<array{float, float, float}>, t: int}> $fonts "family|weight|style" → size/ascent/descent samples
     */
    private function __construct(
        private array $offsets = [],
        private array $pages = [],
        private array $fonts = [],
    ) {}

    public static function empty(): self
    {
        return new self();
    }

    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return self::empty();
        }
        $offsets = [];
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $samples = $data['offsets'][$vc] ?? [];
            $offsets[$vc] = is_array($samples) ? array_values(array_filter($samples, 'is_int')) : [];
        }
        $pages = [];
        foreach (is_array($data['pages'] ?? null) ? $data['pages'] : [] as $path => $entries) {
            if (!is_string($path) || !is_array($entries)) {
                continue;
            }
            foreach (BeaconReport::VIEWPORTS as $vc) {
                $e = $entries[$vc] ?? null;
                if (is_array($e) && is_string($e['lcp'] ?? null) && is_int($e['t'] ?? null)) {
                    $pages[$path][$vc] = ['lcp' => $e['lcp'], 't' => $e['t']];
                }
            }
        }

        $fonts = [];
        foreach (is_array($data['fonts'] ?? null) ? $data['fonts'] : [] as $key => $entry) {
            if (!is_string($key) || !is_array($entry) || !is_int($entry['t'] ?? null) || !is_array($entry['samples'] ?? null)) {
                continue;
            }
            $samples = [];
            foreach ($entry['samples'] as $sample) {
                if (is_array($sample) && count($sample) === 3 && array_is_list($sample)) {
                    $samples[] = [(float) $sample[0], (float) $sample[1], (float) $sample[2]];
                }
            }
            if ($samples !== []) {
                $fonts[$key] = ['samples' => $samples, 't' => $entry['t']];
            }
        }

        return new self($offsets, $pages, $fonts);
    }

    /** @return array{offsets: array<string, list<int>>, pages: array<string, array<string, array{lcp: string, t: int}>>, fonts: array<string, array{samples: list<array{float, float, float}>, t: int}>} */
    public function toArray(): array
    {
        $offsets = [];
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $offsets[$vc] = $this->offsets[$vc] ?? [];
        }

        return ['offsets' => $offsets, 'pages' => $this->pages, 'fonts' => $this->fonts];
    }

    /** Median of the recent samples, damping a single odd (or forged) report. */
    public function offset(string $viewport): ?int
    {
        $samples = $this->offsets[$viewport] ?? [];
        if ($samples === []) {
            return null;
        }
        sort($samples);

        return $samples[intdiv(count($samples), 2)];
    }

    /**
     * Median metrics per web-font face, for FontFallback.
     *
     * @return list<array{family: string, weight: string, style: string, size: float, ascent: float, descent: float}>
     */
    public function fonts(): array
    {
        $out = [];
        foreach ($this->fonts as $key => $entry) {
            [$family, $weight, $style] = explode('|', $key) + ['', '400', 'normal'];
            $median = static function (int $i) use ($entry): float {
                $values = array_column($entry['samples'], $i);
                sort($values);

                return $values[intdiv(count($values), 2)];
            };
            $out[] = ['family' => $family, 'weight' => $weight, 'style' => $style, 'size' => $median(0), 'ascent' => $median(1), 'descent' => $median(2)];
        }

        return $out;
    }

    /**
     * Everything learned that shapes every page: header offsets (and whether enough samples exist to stop
     * asking) and font metrics rounded to whole percent. A change means every cached page is stale.
     */
    public function siteFingerprint(): string
    {
        $parts = [];
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $parts[] = ($this->offset($vc) ?? '-') . '/' . min(count($this->offsets[$vc] ?? []), 3);
        }
        $fonts = array_map(
            static fn(array $f): string => sprintf('%s|%s|%s|%d|%d|%d', $f['family'], $f['weight'], $f['style'], round($f['size']), round($f['ascent']), round($f['descent'])),
            $this->fonts(),
        );
        sort($fonts);

        return implode(';', [...$parts, ...$fonts]);
    }

    /** What was learned for one page: a change means that page's cached copy is stale. */
    public function pageFingerprint(string $path): string
    {
        return implode('/', array_map(fn(string $vc): string => $this->lcp($path, $vc) ?? '-', BeaconReport::VIEWPORTS));
    }

    /**
     * Learned pages, most recently changed first, for the admin screen.
     *
     * @return array<string, array<string, array{lcp: string, t: int}>>
     */
    public function pages(): array
    {
        return array_reverse($this->pages, true);
    }

    /** The measured LCP file for a page ('' = not an image), or null when unknown. */
    public function lcp(string $path, string $viewport): ?string
    {
        return $this->pages[$path][$viewport]['lcp'] ?? null;
    }

    /**
     * What the beacon on this page should still measure.
     *
     * @return list<string> e.g. ['lcp:m', 'lcp:d', 'off:m']
     */
    public function needs(string $path, bool $pageUsesOffset, int $now): array
    {
        $needs = [];
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $entry = $this->pages[$path][$vc] ?? null;
            if ($entry === null || $now - $entry['t'] > self::STALE_AFTER) {
                $needs[] = 'lcp:' . $vc;
            }
        }
        $newest = $this->fonts === [] ? null : max(array_column($this->fonts, 't'));
        if ($newest === null || $now - $newest > self::STALE_AFTER) {
            $needs[] = 'font:d'; // canvas metrics against Arial: trusted from desktop browsers only
        }
        if ($pageUsesOffset) {
            foreach (BeaconReport::VIEWPORTS as $vc) {
                if (count($this->offsets[$vc] ?? []) < 3) {
                    $needs[] = 'off:' . $vc;
                }
            }
        }

        return $needs;
    }

    /**
     * @param list<array{float, float, float}> $samples
     * @param array{float, float, float} $sample
     */
    private static function nearMedian(array $samples, array $sample): bool
    {
        foreach ([0, 1, 2] as $i) {
            $values = array_column($samples, $i);
            sort($values);
            if (abs($values[intdiv(count($values), 2)] - $sample[$i]) > self::FONT_TOLERANCE) {
                return false;
            }
        }

        return true;
    }

    /** Applies a report; returns true when anything changed (so unchanged reports cost no write). */
    public function record(BeaconReport $report, int $now): bool
    {
        $changed = false;
        if ($report->offset !== null) {
            $samples = $this->offsets[$report->viewport] ?? [];
            $samples[] = $report->offset;
            $this->offsets[$report->viewport] = array_slice($samples, -self::OFFSET_SAMPLES);
            $changed = true;
        }
        if ($report->lcp !== null) {
            $entries = $this->pages[$report->path] ?? [];
            $current = $entries[$report->viewport] ?? null;
            $fresh = $current !== null && $now - $current['t'] <= intdiv(self::STALE_AFTER, 2);
            if ($current === null || $current['lcp'] !== $report->lcp || !$fresh) {
                $entries[$report->viewport] = ['lcp' => $report->lcp, 't' => $now];
                unset($this->pages[$report->path]); // re-insert last: insertion order = recency
                $this->pages[$report->path] = $entries;
                $changed = true;
            }
        }
        if ($report->fonts !== [] && $report->viewport === 'd') {
            foreach ($report->fonts as $f) {
                $key = $f['family'] . '|' . $f['weight'] . '|' . $f['style'];
                $samples = $this->fonts[$key]['samples'] ?? [];
                $sample = [round($f['size'], 2), round($f['ascent'], 2), round($f['descent'], 2)];
                if (count($samples) >= 3 && !self::nearMedian($samples, $sample)) {
                    continue; // a forged or odd report cannot drag an established median
                }
                $samples[] = $sample;
                $this->fonts[$key] = ['samples' => array_slice($samples, -self::OFFSET_SAMPLES), 't' => $now];
            }
            if (count($this->fonts) > 32) {
                $this->fonts = array_slice($this->fonts, -32, null, true);
            }
            $changed = true;
        }
        if (count($this->pages) > self::MAX_PAGES) {
            $this->pages = array_slice($this->pages, -self::MAX_PAGES, null, true);
        }

        return $changed;
    }
}
