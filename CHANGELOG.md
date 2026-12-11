# Changelog

## 0.1.0 — unreleased (M0, WordPress)

- Deferred UIkit/theme scripts with server-side pre-initialisation of UIkit geometry.
- Beacon that learns the LCP image and the header offset per viewport class; public, validated REST
  endpoint with a site-wide write budget.
- LCP image priority and lazy-loading after the LCP.
- Metric-matched fallback fonts (size-adjust / ascent / descent measured by the beacon on desktop),
  published as a content-addressed copy of theme.css; removes font-swap layout shift (on by default).
- Optional font preload (off by default).
