# Edge Performance M1 — settings screen, page-cache integration, cleanup (2026-12-11)

**Goal:** make the plugin usable without code: switches and status in wp-admin, and no stale optimised
pages when a page cache sits in front.

## What was built

- **Settings → Edge Performance:** five switches, learned header offsets, font metrics and the last 50
  pages (LCP image per viewport), *Reset learned data*. Save/reset need `manage_options` + nonce and purge
  the page cache. The `edgeperf_settings` filter still wins over saved values (a notice says so).
- **Purge on learning:** the recorder compares what shapes the HTML before and after a report:
  - site-wide fingerprint = header offsets (+ whether enough samples exist to stop asking) and font
    metrics rounded to whole percent → purge all (LiteSpeed `litespeed_purge_all`, FlyingPress
    `Purge::purge_pages`, WP Rocket `rocket_clean_domain`), throttled to once per 10 min, a skipped one
    re-run by wp-cron at the end of the window;
  - page fingerprint = LCP file per viewport → purge that URL (`litespeed_purge_url`,
    `Purge::purge_urls`, `rocket_clean_files`).
- **Optimiser exclusions:** our scripts get `data-edgeperf data-no-defer="1" data-no-optimize="1"
  data-cfasync="false"`; WP Rocket `rocket_delay_js_exclusions` += `data-edgeperf`; the LCP `<img>` gets
  `data-no-lazy="1"`. Checked against LiteSpeed Cache 7.9.5 and WP Rocket 3.24.4 sources; FlyingPress
  documents no filter or attribute (keyword exclusions only) → instructions on the settings screen.
- **Housekeeping:** daily wp-cron deletes `uploads/edgeperf/theme-*.css` unused for 30 days (the copy in
  use has its mtime refreshed once a day). **Uninstall** removes options, transient, cron events, files.

## Lab evidence (wp-greenfield, a fake LiteSpeed Cache mu-plugin logging the calls)

| Check | Result |
|---|---|
| 4 visits (2 pages × m/d) | 4 beacons 204; `purge_url /team/` for LCP changes, `purge_all` for offsets/fonts; a second purge-all within 10 min deferred |
| Admin screen | renders offsets 86/98 px, 3 font faces, 2 pages; no JS errors |
| Save with fallback fonts off | front-end stops linking `uploads/edgeperf/theme-*.css`; purge-all logged |
| Reset | profile emptied ("Pages (0)"), purge-all logged |
| Cleanup | 31-day-old copy deleted; 5-day-old copy, file in use and foreign file kept |
| Uninstall | options, cron event and our CSS files gone; foreign file kept |
| Front end after M1 (4 pages, fonts delayed 800 ms, 4× CPU) | CLS 0.0010–0.0013; tags carry the new attributes |

## Not covered

- Real cache plugins: LiteSpeed page cache needs a LiteSpeed server; WP Rocket and FlyingPress are paid.
  Calls were verified against their sources/docs and a logging fake, not against the real products.
- Lighthouse was not re-run: M1 adds attributes and admin code only; CLS re-checked instead.
- Joomla (M2).
