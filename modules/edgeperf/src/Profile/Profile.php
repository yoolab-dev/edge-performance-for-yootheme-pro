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

    /** Entries older than this are measured again. */
    public const STALE_AFTER = 30 * 86400;

    /**
     * @param array<string, list<int>> $offsets viewport class → recent samples (newest last)
     * @param array<string, array<string, array{lcp: string, t: int}>> $pages path → viewport class → entry
     */
    private function __construct(
        private array $offsets = [],
        private array $pages = [],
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

        return new self($offsets, $pages);
    }

    /** @return array{offsets: array<string, list<int>>, pages: array<string, array<string, array{lcp: string, t: int}>>} */
    public function toArray(): array
    {
        $offsets = [];
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $offsets[$vc] = $this->offsets[$vc] ?? [];
        }

        return ['offsets' => $offsets, 'pages' => $this->pages];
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
        if ($pageUsesOffset) {
            foreach (BeaconReport::VIEWPORTS as $vc) {
                if (count($this->offsets[$vc] ?? []) < 3) {
                    $needs[] = 'off:' . $vc;
                }
            }
        }

        return $needs;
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
        if (count($this->pages) > self::MAX_PAGES) {
            $this->pages = array_slice($this->pages, -self::MAX_PAGES, null, true);
        }

        return $changed;
    }
}
