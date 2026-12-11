# Experiment 3 — server-side pre-initialisation of UIkit layout (2026-12-11)

**Question:** can UIkit be loaded with `defer` (removing render-blocking JS) without the layout shift
seen in experiments 1–2 (CLS 0.6–0.98 on home/shop/product)?

**Answer: yes.** With `defer` + `preinit` CSS + the `layout` HTML transform, CLS is ≤ 0.04 on all five
pages, FCP drops by 400–590 ms, and the Lighthouse score is equal or better on every page.

Site: wp-woolberry (YOOtheme Pro 5.0.57, WordPress), lab stack on :8354.
Code: `perf-plugin/experiments/yt-perf-experiment.php` (modules `defer`, `preinit`, `layout`).

## What the layout transform does

Diagnosis (no-JS + preinit vs initialised page, box by box) found four things UIkit's JS sizes or reveals:

| Component | Without JS | Fix (server-side, from the component's own options) |
|---|---|---|
| `uk-height-viewport="offset-top: true"` | height 166 px (should be 743) | inline `min-height: calc(100vh - <header>px)` (header = 80 px, constant in the experiment) |
| `uk-slideshow="ratio: W:H; minHeight: N"` | height 0 | `aspect-ratio`/`min-height`/`max-height` on `.uk-slideshow-items` (default ratio 16:9) |
| `.uk-slideshow-items > *` | every slide `display:none` until JS marks `.uk-active` → LCP image invisible | CSS: `.uk-slideshow-items:not(:has(>.uk-active))>:first-child{display:block}` |
| `[uk-grid]` without class `uk-grid` | grid gutters missing | add class `uk-grid` |
| `[uk-icon]` | 0×0 until the SVG is injected | CSS: 20×20 inline-block placeholder |

The CSS rules switch themselves off once UIkit initialises (`:not(.uk-icon)`, `:not(:has(>.uk-active))`).

## Lighthouse (mobile, simulated throttling, median of 5)

Score / CLS; FCP and LCP in ms.

| Page | Original | defer+preinit | defer+preinit+layout |
|---|---|---|---|
| home | 88 / 0.000 · FCP 2211 · LCP 3377 | 66 / 0.659 | **89 / 0.002** · FCP 1803 · LCP 3379 |
| shop `/new-in/` | 86 / 0.001 · FCP 2244 · LCP 3754 | 57 / 0.765 | **88 / 0.039** · FCP 1651 · LCP 3829 ¹ |
| product | 77 / 0.001 · FCP 2198 · LCP 5477 | 55 / 0.601 | **80 / 0.004** · FCP 1801 · LCP 5104 ¹ |
| stories | 86 / 0.000 · FCP 2191 · LCP 3827 | 89 / 0.038 | **89 / 0.038** · FCP 1652 · LCP 3680 |
| about | 86 / 0.000 · FCP 2224 · LCP 3828 | 88 / 0.002 | **88 / 0.002** · FCP 1653 · LCP 3829 |

TBT: 40–93 ms → 12–36 ms.

¹ Re-run (`out/exp3b-wpw-dpl`) after adding the first-slide CSS rule. Without it, shop scored 81 with
LCP 5011 ms: the LCP image sits in a slideshow and stayed hidden until the deferred JS ran.

Raw reports: `out/exp3-wpw-{base,dp,dpl}/`, `out/exp3b-wpw-dpl/`.

## Safety check

After UIkit has initialised (load + 2.5 s, reduced motion), variant vs original screenshots at
412×823 and 1440×900:

- product, shop, stories: 0 differing pixels at both widths.
- home, about: 0.2–2.8 % differing pixels — all inside autoplaying `<video>` heroes (different frame,
  because playback starts later). Text, images and positions are identical. Original-vs-original
  noise is 0 px, so the difference is real but only temporal.
- No console errors or page errors on any page.

## Limits (what this rung did not cover)

- One site, one theme style, mobile Lighthouse in a local lab (no real network, nginx max-age 0).
- Header offset is hard-coded (80 px). The real plugin must derive it per breakpoint (from the
  header layout settings or a one-off measurement in the customizer).
- Not modelled: `uk-height-viewport` with `offset-bottom`/`expand`, `uk-slider` sizing, `uk-grid`
  masonry/parallax, `uk-height-match`, `uk-sticky` placeholders, `uk-margin` wrap classes. Residual
  shifts of 10–130 px remain below the fold on shop/stories (within CLS budget here, not guaranteed
  elsewhere).
- The HTML transform is regex-based on the final page; the real plugin should apply it from the
  layout JSON / element render step instead.
- Joomla not tested in this first run (see the validation section below).
- Field data (CrUX/RUM) not measured — lab only.

---

# Validation on more sites (2026-12-11)

Same experiment on two more lab sites: **wp-greenfield** (YOOtheme 5.0.55, WordPress, different style)
and **jm-woolberry** (YOOtheme 5.0.57, **Joomla** 6.2). The core file is shared; Joomla wiring is
`perf-plugin/experiments/joomla/template_bootstrap.php` (YOOtheme's system plugin requires every
`templates/*/template_bootstrap.php`, so no extension install is needed in the lab).

## What the new sites taught us (code changed accordingly)

| Finding | Site | Fix |
|---|---|---|
| Header height differs per breakpoint (86 px mobile / 98 px desktop) and per site (80, 81) | greenfield, jm | `--ytperf-offset` custom property set per breakpoint (@m = 960 px); values in `HEADER_OFFSETS` per lab host. **The real plugin must measure it.** |
| `uk-height-viewport="property: height"` sets `height`, not `min-height` | greenfield | honour `property` |
| `offset-bottom: 20` = 20 % of the viewport (`80vh`) | greenfield | numeric → `vh`, `Npx` → px; `true`/selectors still skipped |
| `uk-cover` video inside a `uk-sticky` section covers the whole viewport until JS sets `position: sticky` (CLS 0.104) | greenfield | CSS `[uk-sticky]:not(.uk-sticky):has(>[uk-cover]){position:relative}` |
| Web-font swap moves a bottom-aligned hero panel (CLS 0.112). **Also happens on the original page when fonts are slow** — deferring UIkit only exposes it because the first paint comes earlier | greenfield | new module `preload`: `<link rel=preload as=font>` for the Latin subset of each `@font-face` in theme.css |
| Joomla prints `newsletter.js`/`search.js` as `type="module"` **before** UIkit; modules and defer scripts share one ordered queue, so they ran first → `UIkit.util` undefined (JS error on every page) | jm | `defer` now moves the deferred UIkit/theme tags in front of the first preceding module script |

## Lighthouse (mobile, median of 5) — score / CLS, FCP ms, LCP ms

### wp-greenfield

| Page | Original | defer+preinit | +layout | +layout+preload |
|---|---|---|---|---|
| home | 89 / 0.003 · 1951 · 3531 | 82 / 0.174 | 91 / 0.002 | **95 / 0.001** · 1504 · 2780 |
| the-club | 89 / 0.003 · 1952 · 3453 | 73 / 0.547 | 93 / 0.104 ¹ | **96 / 0.001** · 1352 · 2663 |
| news | 77 / 0.003 · 1952 · 6153 | 62 / 0.365 | 76 / 0.111 | **79 / 0.001** · 1351 · 5553 |
| team | 76 / 0.003 · 1802 · 6603 | 78 / 0.011 | 78 / 0.011 | **77 / 0.001** · 1202 · 6303 |

¹ before the `uk-cover` rule.

### jm-woolberry (Joomla)

| Page | Original | defer+preinit+layout | +preload |
|---|---|---|---|
| home | 92 / 0.000 · 2105 · 3003 | **93 / 0.002** · 1501 · 3077 | 92 / 0.001 · 1501 · 3153 |
| shop | 87 / 0.000 · 2105 · 3752 | **90 / 0.017** · 1502 · 3527 | 92 / 0.017 · 1502 · 3323 |
| product | 77 / 0.000 · 2089 · 5701 | **80 / 0.001** · 1501 · 5252 | 79 / 0.001 · 1502 · 5629 |
| stories | 92 / 0.003 · 1901 · 3154 | **92 / 0.038** · 1503 · 3303 | 91 / 0.036 · 1502 · 3377 |
| about | 88 / 0.000 · 2081 · 3602 | **90 / 0.001** · 1501 · 3528 | 89 / 0.001 · 1501 · 3677 |

Font preload is a clear win on greenfield (bold condensed display fonts in a bottom-aligned hero) and
neutral (±1–2, within noise) on Woolberry. It should be on by default but limited to the fonts the first
screen actually uses.

## Safety check (after JS init, 412×823 and 1440×900)

- greenfield: 0 px difference except frames of autoplaying hero videos (home, the-club); no console
  errors or warnings.
- jm-woolberry: after the script-order fix, 0 px difference except hero videos (home, about); no
  errors from the variant. One 404 appears on the **original** home page too (pre-existing).
- The jm-woolberry Lighthouse numbers above were taken **before** the script-order fix (the error broke
  some JS behaviour, not first paint); not re-measured. wp-woolberry was not re-measured with `preload`.

## Conclusion

Across 3 sites, 2 CMSs and 14 pages, deferring UIkit with server-side pre-initialisation keeps CLS ≤ 0.04,
cuts FCP by 400–600 ms and never lowers the score beyond run-to-run noise (worst: −1). Each new site surfaced a new UIkit/YOOtheme case, so
the real plugin needs: measured header offsets, a tested component matrix, script-order handling, and a
per-site safety check (no-JS vs JS box comparison) it can run itself.

Next lever (not in this experiment): LCP. On greenfield news the LCP is a `uk-img` background whose URL
only exists in `data-src`/`data-sources` until JS runs ("not discoverable"); on team it is a plain `<img>`
without `fetchpriority=high`. Both need the exact LCP element — the layout JSON's job.
