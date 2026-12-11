# Edge Performance for YOOtheme Pro

Makes YOOtheme Pro sites paint sooner without breaking their layout. Open source, GPL-2.0-or-later.

**Status:** M0 (WordPress), not released. Spec: [`../docs/specs/edge-performance.md`](../docs/specs/edge-performance.md).
Evidence: [`../perf-lab/results/`](../perf-lab/results/).

## What it does

YOOtheme Pro loads UIkit and its theme scripts as render-blocking JavaScript. Deferring them naively makes
the page jump (CLS up to 0.98), because UIkit sizes many components only from JS. This plugin:

1. **Learns** from real visits: a small inline script reports the page's LCP image and the header offset
   UIkit computed, per viewport class (mobile < 960 px, desktop). No cookies, no user data.
2. **Defers** UIkit, icons, `theme.js` and `custom.js`, and writes UIkit's initial geometry into the HTML
   (slideshows, grids, viewport heights, icons, drops/modals), so the first paint already looks final.
   A page whose layout needs the header offset stays untouched until that offset is learned.
3. **Loads the LCP image first**: `fetchpriority="high"` on the measured LCP, `loading="lazy"` on every
   image after it (removing YOOtheme's own hint when it points at the wrong image).

4. **Stops font swaps from moving text**: while web fonts load, text uses Arial scaled to the web font's
   measured width and line metrics (`size-adjust`, `ascent-override`), served as a copy of theme.css in
   `uploads/edgeperf/`. No extra download.

Font preloading exists but is **off by default**: it helped one lab site and hurt another.

## Requirements

YOOtheme Pro 5.0.x as the active theme, WordPress 6.4+, PHP 8.1+. Without YOOtheme Pro the plugin is inert.

## Settings (M0)

Filter `edgeperf_settings` (all optional):

```php
add_filter('edgeperf_settings', fn () => ['defer' => true, 'lcp' => true, 'beacon' => true, 'font_fallback' => true, 'font_preload' => false]);
```

The learned profile is the option `edgeperf_profile` (not autoloaded). Delete it to re-learn.

## Development

```bash
composer install
composer check        # Pint, PHPStan level 8, Pest unit tests, node tests for the beacon
bin/build.sh wordpress 0.1.0-dev   # dist/edgeperf-wordpress-0.1.0-dev.zip + SHA256SUMS
```

All commands are pinned to CPU cores 0-7 (`taskset`). Lab e2e: see `perf-lab/`.

## Compatibility notes

- Page caches store the optimised HTML. Until M1 adds purge integration, clear the page cache after the
  profile changes (first days of learning).
- If another optimiser also defers or delays JS, exclude `uikit*.js`, `theme.js` and the inline
  `#edgeperf-beacon` script from it.
