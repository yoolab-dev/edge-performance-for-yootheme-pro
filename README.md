# Yoolab Edge Performance for YOOtheme Pro

Makes YOOtheme Pro sites paint sooner without breaking their layout. Open source (MIT).

**Status:** 0.1.3 (WordPress and Joomla). Spec: [`docs/spec.md`](docs/spec.md).
Evidence (lab measurements): [`docs/results/`](docs/results/).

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
   `uploads/edgeperf/` (WordPress) or `media/edgeperf/` (Joomla). No extra download.

Two switches are **off by default**; measure before enabling them:

- **Font preloading** helped one lab site and hurt another.
- **Wait for the first section** holds the first paint until the first section's HTML has arrived. It stops
  galleries from resizing when the browser paints a half-received page; the first paint comes a little later.

## Requirements

YOOtheme Pro 5.0.60 or newer (5.0.x) as the active theme: older versions have a known remote code
execution hole (CVE-2026-154967) in YOOtheme itself; WordPress 6.4+ or Joomla 5/6 (tested on 6.2); PHP 8.3+, MySQL/MariaDB
on Joomla. Without YOOtheme Pro the plugin is inert.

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

## Joomla

Install `edgeperf-joomla-<version>.zip` and enable **System - Yoolab Edge Performance for YOOtheme Pro**. Its
options hold the same switches and, on the *Learned* tab, what visits taught the site and a reset (super
users only, CSRF token checked).

- Beacon endpoint: `index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw` (POST only).
- Stored data: table `#__edgeperf_store` (profile, write budget, timestamps), published stylesheets in
  `media/edgeperf/` (unused copies deleted after 30 days, checked at most daily on a beacon request).
  Uninstalling drops the table and the files.
- **System - Page Cache:** the entry of a page whose LCP changed is removed; offsets or font metrics
  changes clear the page cache (at most once per 10 minutes); saving the plugin options clears it. If
  another plugin adds parts to the page-cache key, that page's entry is not found and simply expires
  (15 minutes by default).

## Development

```bash
composer install
composer check        # Pint, PHPStan level 8, Pest unit tests, node tests for the beacon
bin/build.sh all 0.1.0-dev   # dist/edgeperf-{wordpress,joomla}-0.1.0-dev.zip + SHA256SUMS
```

All commands are pinned to CPU cores 0-7 (`taskset`). Lab e2e: see `perf-lab/`.

## Compatibility notes

- **Page caches (LiteSpeed Cache, FlyingPress, WP Rocket):** detected automatically. When a visit teaches
  something new, the affected cached page is purged (its LCP image), or every page (header offset, font
  metrics). Each page is purged at most once per 10 minutes, and the whole cache at most once per 10
  minutes; a purge held back by that limit runs when the 10 minutes end (WordPress: wp-cron; Joomla: the
  next visit's beacon). Other page caches: clear them after the first days of learning.
- **Their JS optimisers:** our scripts carry `data-edgeperf data-no-defer="1" data-no-optimize="1"
  data-cfasync="false"`, which LiteSpeed Cache and Cloudflare Rocket Loader honour; WP Rocket's delay JS
  is told to skip `data-edgeperf`; the LCP image carries `data-no-lazy="1"` (LiteSpeed, WP Rocket).
- **FlyingPress** has no API for exclusions: add the keyword `edgeperf` to *Delay JavaScript* exclusions
  and the LCP image file names (shown on the settings screen) to lazy-load exclusions.
- Other optimisers that defer or delay JS: exclude `uikit*.js`, `theme.js` and `#edgeperf-beacon`.

## License

MIT (GPL-compatible, so it can be combined with WordPress and Joomla); see `LICENSE`. Release 0.1.0
was published under GPL-2.0-or-later and stays available under it. YOOtheme Pro and UIkit are not
included; see `NOTICE`.

YOOtheme and YOOtheme Pro are trademarks of YOOtheme GmbH. This project is not affiliated with,
endorsed by or sponsored by YOOtheme GmbH; the name is used only to say what it works with.
