# Yoolab Edge Performance for YOOtheme Pro — specification (draft v0.1)

- **Date:** 2026-12-11 · **Status:** draft v0.1. M0 (WordPress) implemented in `perf-plugin/`: `composer check` green (51 Pest + 7 node tests, PHPStan 8, Pint), opengrep 0 findings; lab e2e on 2 sites, 9 pages: every page +1…+6 points, beacon learned the same offsets as the hand measurements. M3 step 1 (metric-matched fallback fonts) closed greenfield /news/ CLS 0.112 → 0.000 (`perf-lab/results/2026-12-11-m3-font-fallback.md`); all 9 lab pages CLS ≤ 0.04. Results: `perf-lab/results/2026-12-11-m0-plugin.md`. M0 committed (88a1e31), M3 step 1 committed (f25e4bb). M1 (settings screen, cache purge for LiteSpeed/FlyingPress/WP Rocket, optimiser exclusions, cleanup, uninstall) committed (2a6d073). M2 (Joomla 5/6 system plugin) implemented and lab-tested on jm-woolberry, Joomla 6.2 (`perf-lab/results/2026-12-11-m2-joomla.md`), committed (84a4a09). 0.1.0 release checks done (`perf-lab/results/2026-12-11-release-0.1.0.md`): 13/14 lab pages gain or hold, mean +3.4; security review fixed. Not released.
- **Research:** [`../research/2026-12-10-performance-plugin-research.md`](../research/2026-12-10-performance-plugin-research.md)
- **Evidence:** `perf-lab/results/` — baseline, experiments 1–4 (3 sites, WordPress + Joomla).
- **Portfolio:** plugin #7 in [`../plugin-portfolio.md`](../plugin-portfolio.md). The portfolio row says
  "critical CSS, unused UIkit removal, font preload"; the experiments changed the plan (see §2).
- **Name:** Yoolab Edge Performance for YOOtheme Pro. Code prefix `edgeperf`: namespace `EdgePerf\`,
  REST namespace `edgeperf/v1`, option `edgeperf_profile`, CSS custom property `--edgeperf-offset`.
- **Package:** own repository `perf-plugin/`, same shape as `dark-mode/`.
- **Licence:** MIT (0.1.0 was GPL-2.0-or-later), every feature open source.
- **Target:** YOOtheme Pro 5.0.x. WordPress first, Joomla in M2. 5.1 only once released.

## 1. The problem

YOOtheme Pro prints UIkit, its icons and `theme.js` as render-blocking scripts on the public site. Nothing
can paint until ~90 KB of JS has downloaded and run. Deferring them naively breaks the layout (CLS up to
0.98): UIkit's CSS sizes or hides many components only through classes and inline styles its JS adds.

## 2. What the experiments proved (and what changed)

| Lever | Result | In the plugin |
|---|---|---|
| `defer` + server-side pre-initialisation of UIkit geometry | CLS ≤ 0.04 on 14 pages / 3 sites / 2 CMSs; FCP −400…600 ms; score never lower beyond noise | **Core** |
| `loading="lazy"` after the measured LCP image | LCP −0.7…1.9 s on image-heavy pages | **Core** |
| `fetchpriority` on the measured LCP | no gain in the lab (bandwidth-bound) | kept, cheap; corrects YOOtheme's own wrong guess |
| Font preload (all Latin subsets) | +4…6 on one site, −3…5 on another | **off by default**; per-site switch |
| Metric-matched fallback fonts (M3) | font-swap CLS 0.112 → 0.000, no extra bytes | **on by default** |
| `font-display: swap` copy of theme.css | no gain | dropped |
| HTML-only LCP guess | wrong element on 2 / 6 pages | replaced by a browser beacon |

Critical CSS / unused-UIkit removal are not in M0–M2: the measured bottleneck was blocking JS and
bandwidth contention, not CSS size.

## 3. How it works

1. **Learn (beacon).** While a page or the site lacks data, a tiny inline script (~2 KB inlined, comments stripped) is added. After
   load it reports, with `navigator.sendBeacon`, to `POST /wp-json/edgeperf/v1/beacon`:
   - the viewport class: `m` (< 960 px, YOOtheme's mobile-header breakpoint) or `d`;
   - the LCP element's image file name (`PerformanceObserver` `largest-contentful-paint`), if it is an image;
   - the header offset UIkit computed for `uk-height-viewport="offset-top: true"` (parsed from the inline
     `min-height: max(0px, -86px + 100vh)` UIkit wrote), if the page has one.
   No cookies, no IP, no user data. Once per session per page (sessionStorage).
2. **Store (profile).** One non-autoloaded option: site header offsets per class (median of the last 5
   reports) and, per URL path, the LCP file name per class (LRU-capped at 1000 paths).
3. **Apply (front end).** Per request, from the profile:
   - **defer**: `defer` on UIkit, icons, theme.js, custom.js (YOOtheme metadata API), and those tags moved
     before any earlier `type="module"` script (Joomla prints some before UIkit);
   - **pre-init CSS + HTML**: see §4. A page that has `offset-top: true` but no learned offset for *both*
     classes is served **unchanged** (no defer) — safety beats speed;
   - **LCP**: `fetchpriority="high"` + `loading="eager"` on the learned mobile LCP (YOOtheme's own hint is
     removed), `<link rel=preload as=image imagesrcset>` when it is a `uk-img` background; `loading="lazy"`
     on every `<img>` after the later of the mobile/desktop LCP elements;
   - **font preload** (opt-in).
   All HTML rewrites skip `<script>` blocks (WooCommerce embeds `<img>` in JS strings).
4. **Never** in the customizer, admin, feeds, REST, AJAX, or when YOOtheme is not the active theme.

## 4. Pre-initialisation rules (from the experiments)

| Component | Before UIkit runs | Rule |
|---|---|---|
| `[uk-drop]`, `[uk-dropdown]`, `[uk-modal]`, `[uk-offcanvas]` | rendered open | CSS `display:none` until the class exists |
| `[uk-icon]` | 0×0 | CSS 20×20 placeholder until `.uk-icon` |
| `.uk-slideshow-items` | all slides hidden | CSS: first child visible until one is `.uk-active` |
| `[uk-slideshow]` | height 0 | HTML: `aspect-ratio`/`min-height`/`max-height` on `.uk-slideshow-items` (default 16:9; `ratio: false` skipped) |
| `[uk-grid]` | no `uk-grid` class | HTML: add the class |
| `[uk-height-viewport]` | no height | HTML: `min-height` (or `height` with `property: height`) = `100vh` − `var(--edgeperf-offset)` (offset-top) − `offset-bottom` (number = vh, `Npx`); `expand` / selector offsets skipped |
| `[uk-cover]` in an un-initialised `[uk-sticky]` | covers the viewport | CSS `position:relative` on the sticky parent until `.uk-sticky` |

Every CSS rule switches itself off once UIkit initialises; UIkit's own inline styles override the HTML ones.

## 5. Security and privacy

- The beacon endpoint is public (pages may be cached). Input is validated strictly: viewport class enum;
  file name `^[A-Za-z0-9._-]{1,150}\.(avif|webp|jpe?g|png|gif|svg)$`; offset integer 0–400; path starts
  with `/`, ≤ 200 chars, no control characters. Anything else → 400, nothing stored.
- Write budget: at most 60 stored reports per minute site-wide (no per-IP tracking, so no IP storage).
  Unchanged values are not re-written.
- Poisoning impact is bounded: a wrong LCP name only moves where lazy-loading starts (or matches nothing);
  a wrong offset only affects the first paint (UIkit rewrites the same inline property on init) and is
  damped by the median. M1 lets the admin lock values.
- Logs: one structured line per profile change (`edgeperf {"event":…}`), no request data.

## 6. Milestones

- **M0 (WordPress):** core transforms + profile + beacon + REST + output buffer; constants/filters for
  settings; Pest unit tests, PHPStan 8, Pint; lab e2e on wp-woolberry and wp-greenfield (learn → apply →
  Lighthouse + safety checks).
- **M1:** admin screen (status per page, switches, lock/reset profile), cache-plugin integration
  (purge on profile change: LiteSpeed Cache, FlyingPress, WP Rocket; exclude our inline script from their
  JS optimisation), uninstall.
- **M2:** Joomla (system plugin; `templates/*/template_bootstrap.php` proved the hook points).
- **M3:** font handling by measurement (beacon reports font-swap shifts; metric-override fallbacks);
  desktop LCP hints; `uk-slider`, `uk-height-match`, `uk-margin` wrap rules. Measured 2026-12-11
  (`perf-lab/results/2026-12-11-m3-remaining-shifts.md`): sliders caused no shift and `uk-height-match` is
  unused on the lab sites, so both are dropped; static stacked grids (`uk-child-width-1-1`) implemented;
  `uk-margin` wrap on flex lists handled with a CSS row gap read from theme.css.

## 7. Open questions

- Name (provisional) and whether it stays separate from Bifrost's "Edge" family.
- Whether to ship a CLI safety check (no-JS vs JS box comparison) for site owners, or keep it lab-only.
