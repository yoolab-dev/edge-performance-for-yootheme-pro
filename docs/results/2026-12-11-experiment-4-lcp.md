# Experiment 4 — LCP (2026-12-11)

**Question:** after experiment 3 (deferred UIkit, CLS fixed), LCP is still 3.5–6.6 s on mobile. Do server-side
hints on the *right* image bring it down?

**Answer:** priority hints alone do **not** help; lazy-loading everything after the LCP image **does**
(−0.7 to −1.9 s on image-heavy pages). Font preload is site-dependent.

Sites: wp-woolberry (:8354) and wp-greenfield (:8350), WordPress. Lighthouse mobile, median of 5.
Code: `perf-plugin/experiments/yt-perf-experiment.php`, modules `lcpmap`, `lazy` (+ `preload` from exp 3).

## Method — "learned" LCP instead of guessing

A first-media-in-`#tm-main` heuristic picked the wrong element on 2 of 6 pages (a video hidden on mobile on
woolberry /about/, a decorative PNG on greenfield /team/): HTML alone does not say what is visible per
breakpoint. So the experiment uses the approach mature cache plugins call automatic LCP detection: the
browser measures the LCP element and reports it. Here Playwright plays the beacon
(lab Playwright script `lcp-learn.mjs`, not shipped, 412×823 mobile) and writes `lcp-map.json`
(`{"host/path": "<basename of the LCP image URL>"}`); the server applies hints to the element that contains
that file name. Video LCPs (woolberry home, greenfield the-club) are out of scope.

Survey of the LCP element (mobile):

| Case | Pages |
|---|---|
| `<img>` with `loading="lazy"` | woolberry shop, stories (YOOtheme marked a *different* image `fetchpriority=high`) |
| `<img>`, no priority | product (both sites), team, about |
| `uk-img` background — URL only in `data-src`/`data-sources` until JS runs | greenfield news |
| `<video>` | woolberry home, greenfield the-club |

Finding: **YOOtheme already sets `fetchpriority="high"` on its own guess** (first layout image) and is
sometimes wrong (woolberry /stories/). `lcpmap` drops YOOtheme's hint when it knows the real LCP, so only
one image competes at high priority.

## Results — score / LCP ms

A = exp 3 best (`defer,preinit,layout,preload`), B = A + `lcpmap`,
C = `defer,preinit,layout,lcpmap,lazy` (no font preload), D = C + `preload`.

| Page | Original ¹ | A | B | C | D |
|---|---|---|---|---|---|
| woolberry shop | 86 / 3754 | 86 / 4054 | 85 / 4281 | **90 / 3530** | 85 / 4282 |
| woolberry product | 77 / 5477 | 77 / 5928 | 77 / 6002 | **79 / 5254** | 77 / 5777 |
| woolberry stories | 86 / 3827 | 86 / 4053 | 85 / 4278 | **88 / 3754** | 85 / 4277 |
| woolberry about | 86 / 3828 | 85 / 4205 | 85 / 4278 | **91 / 3452** | 88 / 3840 |
| greenfield home | 89 / 3531 | 94 / 2866 | **95 / 2778** | 91 / 3378 | **95 / 2788** |
| greenfield news | 77 / 6153 | 79 / 5553 | 77 / 6602 | 79 / 4801 (CLS 0.111) | **83 / 4729** |
| greenfield team | 76 / 6603 | 77 / 6302 | 77 / 6303 | **81 / 5177** | 80 / 5253 |

¹ From experiment 3 (`exp3-wpw-base`, `exp3-wpg-base`). CLS ≤ 0.04 everywhere except C on greenfield
news (font swap, see below).

## Why priority hints did nothing

In the lab every request finishes in < 300 ms; the 4–6 s LCP is Lighthouse's **simulated slow 4G**
(~1.6 Mbit/s), where everything requested at the same time shares the bandwidth. The LCP image is already
discovered early and fetched at High priority. What delays it is **competing bytes**: eager images below
the fold (greenfield news 1.1 MB, team 1.2 MB, measured with lab Playwright script `offscreen.mjs`, not shipped) and, with
`preload`, 5 web fonts (134 KB) on woolberry.

`lazy` (`loading="lazy"` on every `<img>` after the LCP image in document order) cut the below-the-fold
eager bytes to 36 KB (news) and 232 KB (team). On woolberry shop/product the remaining eager images are
neighbouring slides that UIkit's slideshow deliberately pre-loads after init; not worth fighting.

## Font preload is site-dependent

- greenfield: required — without it the web-font swap moves the bottom-aligned news hero (CLS 0.111) and
  home loses 4 points.
- woolberry: harmful — 5 fonts (134 KB) compete with the LCP image; −3 to −5 points.

The plugin should not preload every Latin subset. Options to test: preload only the font(s) used by the
first screen's text (needs the same beacon), or remove the swap shift without bytes via fallback
`@font-face` metric overrides (`size-adjust`, `ascent-override`).

## Safety

- Scroll-to-bottom check (lab Playwright script `scrollcheck.mjs`, not shipped, 7 pages): every visible image loads; same
  visible-image count as the original.
- **Bug found and fixed:** the `<img>` regex rewrote markup inside a `<script>` (WooCommerce variation
  gallery JSON on product pages) → `Unexpected identifier 'lazy'`. All HTML transforms now skip
  `<script>` blocks (`outside_scripts()`). The C/D product numbers above were measured with the bug
  (one inline script failed); not re-measured.

## Conclusions for the plugin

1. **Lazy-after-LCP is the LCP lever**; it needs the exact LCP element per page and device → a small
   field beacon (PerformanceObserver `largest-contentful-paint`) that reports to the server, cached per URL
   template. Without a report, fall back to YOOtheme's own behaviour (no change).
2. Priority hints are secondary; keep them (correcting YOOtheme's wrong guess) but they do not move the lab
   score.
3. Font handling must be measured per site (beacon can also report layout shifts caused by font swaps).
4. Every HTML transform must skip `<script>`/JSON blocks.

Gaps: mobile only (desktop LCP elements differ); WordPress only for exp 4 (Joomla not run); lab network
simulation, not field data; video LCP untouched.
