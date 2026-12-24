# Changelog

## [Unreleased]

### Added

- Option **Wait for the first section** (`hold_paint`, off by default): the browser paints only once the first
  section's HTML has arrived (`<link rel="expect" blocking="render">`). It removes an intermittent layout shift on
  pages with galleries that also happens without this plugin. Browsers without support are expected to ignore it.

### Changed

- The plugin is now named **Yoolab Edge Performance for YOOtheme Pro** (Joomla: *System - Yoolab Edge Performance for
  YOOtheme Pro*). Folder, settings and learned data keep their names, so it updates in place.

## 0.1.3 — 2026-12-24

### Fixed

- WordPress in a subfolder (`example.com/blog`), in its own directory, or with a moved `wp-content`: the
  theme stylesheet was not found, so size-matched fallback fonts, font preload and the `uk-margin` row
  spacing silently did nothing. URLs are now mapped through `content_url()`.
- Right-to-left sites: the RTL theme stylesheet (`theme.N.rtl.css`) was not recognised, with the same effect.

### Changed

- **Minimum YOOtheme Pro is now 5.0.60**, the first 5.0.x without CVE-2026-154967 (remote code execution in
  YOOtheme itself). It is a declared requirement: the plugin does not refuse to run on older versions.
- **Requires PHP 8.3 or newer** (was 8.1). PHP 8.1 is out of support and 8.2 ends on 2026-12-31. WordPress refuses to activate the plugin on older PHP (`Requires PHP`); on Joomla the installer now refuses to install or update it there.
- **Author:** Lucas C.S. (https://github.com/lucascouts) in the WordPress plugin header and the
  Joomla manifest, which showed no author before.

## 0.1.2 — 2026-12-11

- Layout pre-initialisation for always-stacked grids (`uk-child-width-1-1`, no responsive widths, no
  masonry/parallax): the grid and item classes UIkit would add are written on the server, so the items
  no longer move down when UIkit runs. Lab: Joomla Woolberry /about/stories desktop CLS 0.039 → 0.001
  (a shift the theme had even without this plugin), Greenfield team page 0.025 → 0.009; no page worse.
- Lists with `uk-margin` that wrap (filter subnavs, button rows) keep their row spacing before UIkit runs:
  a row gap equal to the theme's `.uk-margin-small-top`, read from theme.css, until UIkit marks the rows.
  Lab: Greenfield /match/ desktop CLS 0.035 → 0.012.

## 0.1.1 — 2026-12-11

- **Licence:** MIT instead of GPL-2.0-or-later. Release 0.1.0 keeps its GPL-2.0-or-later grant.
- Purges held back by the 10-minute throttle are no longer dropped: they are queued and run once the
  window ends (WordPress: one wp-cron event, `edgeperf_purge_pending`; Joomla: the first beacon request
  after the window). The queue keeps at most 200 pages and turns into one full purge beyond that.
  Joomla now also retries a held-back full purge.
- New log event `cache.purge_deferred` (scope, count, queue size, due time) for every held-back purge.
- Reproducible packages: the same commit builds byte-identical zips (file times from the last
  commit, UTC, sorted entries).
- Verified against the real LiteSpeed Cache 7.9.4 on OpenLiteSpeed: per-page and full purge, throttle,
  wp-cron catch-up, optimiser exclusions in defer and delay modes.

## 0.1.0 — 2026-12-11 (WordPress and Joomla)

- Deferred UIkit/theme scripts with server-side pre-initialisation of UIkit geometry.
- Beacon that learns the LCP image and the header offset per viewport class; public, validated REST
  endpoint with a site-wide write budget.
- LCP image priority and lazy-loading after the LCP.
- Metric-matched fallback fonts (size-adjust / ascent / descent measured by the beacon on desktop),
  published as a content-addressed copy of theme.css; removes font-swap layout shift (on by default).
- Optional font preload (off by default).
- Settings screen (switches, learned data, reset); settings saved in an option, `edgeperf_settings`
  filter still wins.
- Page-cache integration: LiteSpeed Cache, FlyingPress and WP Rocket are purged per page when its LCP
  changes, and fully (throttled to once per 10 min) when offsets or font metrics change; our scripts and
  the LCP image are marked so their optimisers leave them alone.
- Daily cleanup of unused published stylesheets; uninstall removes all stored data.
- Joomla 5/6 system plugin: same optimisations, options screen with learned data and reset, beacon via
  com_ajax, profile in `#__edgeperf_store`, Joomla page-cache purge (per page and full).
- Hardening from the pre-release security review: report paths limited to plain URL paths (no dot or
  empty segments, query, fragment, encoded dot/slash); font metrics limited to realistic ranges and
  ignored when far from an established median; published stylesheets rounded to whole percent and
  capped at 100 copies; each page purged at most once per 10 minutes.
