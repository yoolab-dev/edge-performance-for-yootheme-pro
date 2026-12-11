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

## Settings

**Settings → Edge Performance** (administrators only): the feature switches, what has been learned
(header offsets, font metrics, LCP image per page) and **Reset learned data**. Saving or resetting purges
the page cache.

The filter `edgeperf_settings` receives the saved values and wins over them (for code-managed sites):

```php
add_filter('edgeperf_settings', fn (array $v) => ['font_preload' => false] + $v);
```

Stored data: options `edgeperf_profile` (not autoloaded) and `edgeperf_settings`, published stylesheets
in `uploads/edgeperf/` (deleted after 30 days unused, by a daily wp-cron task). Uninstalling the plugin
removes all of it.

## Development

```bash
composer install
composer check        # Pint, PHPStan level 8, Pest unit tests, node tests for the beacon
bin/build.sh wordpress 0.1.0-dev   # dist/edgeperf-wordpress-0.1.0-dev.zip + SHA256SUMS
```

All commands are pinned to CPU cores 0-7 (`taskset`). Lab e2e: see `perf-lab/`.

## Compatibility notes

- **Page caches (LiteSpeed Cache, FlyingPress, WP Rocket):** detected automatically. When a visit teaches
  something new, the affected cached page is purged (its LCP image), or every page (header offset, font
  metrics; at most once per 10 minutes). Other page caches: clear them after the first days of learning.
- **Their JS optimisers:** our scripts carry `data-edgeperf data-no-defer="1" data-no-optimize="1"
  data-cfasync="false"`, which LiteSpeed Cache and Cloudflare Rocket Loader honour; WP Rocket's delay JS
  is told to skip `data-edgeperf`; the LCP image carries `data-no-lazy="1"` (LiteSpeed, WP Rocket).
- **FlyingPress** has no API for exclusions: add the keyword `edgeperf` to *Delay JavaScript* exclusions
  and the LCP image file names (shown on the settings screen) to lazy-load exclusions.
- Other optimisers that defer or delay JS: exclude `uikit*.js`, `theme.js` and `#edgeperf-beacon`.
