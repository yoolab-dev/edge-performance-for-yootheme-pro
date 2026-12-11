# Edge Performance M3 (first step) — metric-matched fallback fonts (2026-12-11)

**Problem:** with UIkit deferred, the first paint comes before the web fonts. When they arrive, text
reflows; on wp-greenfield /news/ a bottom-aligned hero panel moved (CLS 0.112, the only page over 0.1 in
M0). Font preload fixed it there but cost 3–5 points on wp-woolberry (bandwidth taken from the LCP image).

**Fix:** the technique of next/font / Fontaine. While a web font loads, text uses a local font (Arial)
scaled with `size-adjust` and given the web font's `ascent-override` / `descent-override`, so it takes the
same space; the swap moves nothing. No extra download.

## How the plugin does it

1. The beacon (desktop visitors only — Arial is the reference) measures each loaded web font against
   Arial with canvas at 100 px: width ratio → `size-adjust`; `fontBoundingBoxAscent/Descent` ÷ ratio →
   overrides. Reported once; the profile keeps the median of 5 samples per face.
2. The plugin publishes a content-addressed copy of the page's theme.css in
   `uploads/edgeperf/theme-<hash>.css`: fallback `@font-face` rules first, `"<family> Fallback"` added
   after each measured family in every `font-family` (never inside `@font-face`), relative `url()`s made
   absolute; the `<link>` is swapped. Only families theme.css itself declares are used.

The plugin's own measurement matched the hand measurement exactly (e.g. Sofia Sans Extra Condensed 700:
size-adjust 60.33 %, ascent 149.18 %, descent 49.73 %).

## Results

Font-swap test (web fonts delayed 800 ms, mobile, `PerformanceObserver` layout-shift sum):

| Page | Without | With fallback |
|---|---|---|
| greenfield /news/ | 0.1118 | **0.0010** |
| greenfield / | 0.0028 | 0.0010 |
| greenfield /team/ | 0.0128 | 0.0000 (prototype) |
| woolberry pages | ≤ 0.0008 | 0.0000–0.0018 |

Lighthouse (mobile, median of 5), M0 → M0 + font fallback:

| Page | M0 score / CLS | + fallback score / CLS |
|---|---|---|
| woolberry home / shop / product / stories / about | 91 / 90 / 81 / 88 / 92 | 91 / 91 / 79 / 90 / 91 (CLS ≤ 0.037) |
| greenfield home / the-club / team | 92 / 95 / 81 | 90 / 95 / 81 (CLS ≤ 0.001) |
| **greenfield news** | **78 / 0.112** | **82 / 0.000** |

All 9 pages now have CLS ≤ 0.04. Other differences (±2) are within run-to-run noise.

Safety: screenshots after JS init, plugin off vs on (greenfield, 412/1440): 0 px on news/team; home and
the-club differ only in video frames; no console errors. Published CSS and every font URL answer 200.

## Limits

- Android has no Arial: `local()` fails there and the browser falls through to the theme's own stack —
  today's behaviour, no regression, no gain.
- One reference font (Arial) for every family, including serif ones; good enough here (PT Serif,
  Playfair: CLS 0), not tested on decorative or very narrow fonts beyond Sofia Sans Extra Condensed.
- Old published copies are not cleaned up yet (M1: on profile reset / theme style change).
- WordPress subdirectory installs: the stylesheet path resolution assumes the site at the domain root.
