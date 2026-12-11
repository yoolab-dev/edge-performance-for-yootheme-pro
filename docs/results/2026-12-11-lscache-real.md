# 2026-12-11 — Edge Performance 0.1.0 under real LiteSpeed Cache (OpenLiteSpeed)

Goal: replace the M1 fake-LSCache mu-plugin with the real stack — OpenLiteSpeed page cache plus
the LiteSpeed Cache plugin — and check purge, optimizer exclusions and Lighthouse with cache on.

## Setup

| Item | Value |
|---|---|
| Site | copy of `cmp-wp-greenfield-ref-{html,db}` → volumes `lsws-wpg-{html,db}` (original untouched) |
| Web server | `litespeedtech/openlitespeed:1.9.4-lsphp84` (PHP 8.4), cache module on, `127.0.0.1:8350 → 80` |
| DB | `mariadb:lts` (same pinned digest as `static-lab/compare`), internal network only |
| LiteSpeed Cache | **7.9.4** from wordpress.org (sha256 `cc3aff71…0fe0a5`). 7.9.5 was 1 day old — skipped (7-day rule) |
| Edge Performance | release zip `edgeperf-wordpress-0.1.0.zip` (sha256 `c8f7f592…69c33`) |
| Removed from the copy | `zz-fake-lscache.php`, `yt-perf-experiment.php`, `lcp-map.json` (mu-plugins) |
| Scripts | `perf-lab/scripts/lscache-lab/` (lab workspace, not in this repo) (`lsws-wp.sh` WP-CLI, `learn.mjs`, `optm-check.sh`, `bench.sh`) |

Lab deviations from a real host (documented here, not in a compose file — containers were started by hand):

- `wp-config.php` in the copy has the DB credentials as defaults: lsphp does not inherit container env.
- An extra OLS listener `LabLoopback 127.0.0.1:8350` so wp-cron's loopback to the site URL works
  (the site URL keeps the host port).
- `wp litespeed-purge all` from the CLI container fails ("Could not notify the web server"): it
  calls the site URL, which is not reachable from that container. Cache was cleared by deleting
  `/usr/local/lsws/cachedata` files instead. Not an Edge Performance path.

## Purge — all verified against the real cache

| Step | Expected | Observed |
|---|---|---|
| Two GETs per page | miss → hit | miss → hit on `/`, `/team/`, `/news/` |
| Beacon changes `/team/` LCP | purge that URL only | `x-litespeed-purge: public,cc5_URL.a07aef…` (the `/team/` tag); `/team/` miss, `/` and `/news/` still hit |
| Second change on `/team/` within 10 min | throttled, no purge | no purge header; `/team/` stays hit |
| Header offset changes (3 beacons move the median) | purge all | 3rd beacon: `x-litespeed-purge: public,cc5_`; every page miss afterwards |
| Profile reset, 6 site-level changes during relearning | throttled → one wp-cron catch-up | `edgeperf_purge_all` scheduled at last purge + 10 min; the next beacon (a PHP request) spawned wp-cron at 16:44:37; event consumed; `/`, `/team/`, `/the-club/` came back miss with the learned markup (no `data-needs`) |
| Relearning with real Chrome (3 rounds × m/d × 4 pages) | offsets and fonts learned | offsets m=86, d=98 (same as the original profile), 4 pages, 3 font faces |

Findings:

1. **Throttled per-page purges are dropped.** Only purge-all has a catch-up. If a page's LCP
   changes twice within 10 minutes, the cached copy keeps the first version's hints until the next
   site-wide purge or the cache TTL (LSCache default: 7 days). Impact is a stale preload/priority
   hint, not a broken page. Candidate for 0.1.1: schedule a per-page catch-up like purge-all.
2. **A throttled purge leaves no log line.** The beacon logs `profile.updated` with
   `"purge":"page"`/`"all"`, but nothing says the purge was skipped. Candidate: a
   `cache.purge_throttled` event.
3. **The catch-up purge's own log line is lost on LSAPI.** WordPress closes the wp-cron connection
   before running jobs; OpenLiteSpeed drops lsphp stderr after that, so `cache.purged` from the
   cron run never reaches the log. The purge itself happened (event consumed, pages miss).
   Server behaviour, not ours; worth a note in the troubleshooting docs.
4. Two beacons returned **503** during the first wp-cron run (WordPress ran
   `upgrade.php?step=upgrade_db` on the copied DB; `favicon.ico` got 503 in the same second).
   Core maintenance window, not Edge Performance (it never returns 503). The next round was 100 % 204.

### Fix for findings 1 and 2 (unreleased, after 0.1.0) — verified on both CMSs

Held-back purges now go to a queue (`EdgePerf\PendingPurges`, max 200 items, then one purge-all) and run
when the 10-minute window ends; every deferral logs `cache.purge_deferred`. A queued purge-all keeps its
own due time (pages cannot bring it forward). `composer check`: 76 Pest + 8 node tests, PHPStan, Pint
green; opengrep 0 findings on the changed files; gitleaks passed.

| Step | WordPress + real LSCache (this lab) | Joomla 6.2 page cache (jm-woolberry) |
|---|---|---|
| Page change 1 | purged now (`x-litespeed-purge` with the `/team/` tag) | purged now (entries 3 → 2) |
| Page change 2 within 10 min | `cache.purge_deferred` logged; option `edgeperf_purge_pending` = `["/team/"]`; one wp-cron event at +10 min; page stays hit | `cache.purge_deferred` logged; store row `pending_purges`; page stays cached |
| First beacon after the due time | wp-cron ran (17:26:04), queue and event gone. LSCache could not send the purge header (wp-cron closes the connection first), so it stored it in `litespeed.purge.queue` and sent it on the next uncached PHP request → `/team/` miss | the queued `/about` purge ran in the same request (entries 3 → 1), row gone, `cache.purged` logged |

So on LiteSpeed a deferred purge lands on the first uncached PHP request after wp-cron runs — any
beacon, admin page or cache miss. Finding 3 (cron-time log lines lost on LSAPI) is unchanged: it is
server behaviour.

## Optimizer exclusions

LSCache settings: CSS/JS minify + combine, HTML minify, image lazyload, guest-only off; JS mode
first `defer` (1), then `delayed` (2). Checked on `/`, `/the-club/`, `/news/`, `/team/` and an
unlearned post.

| Check | defer mode | delayed mode |
|---|---|---|
| Our scripts (`data-edgeperf`: UIkit, icons, theme.js, beacon) combined, deferred again or delayed | 0 of 3–4 per page | 0 of 3–4 per page |
| Other scripts | combined into 1 bundle, deferred | combined into 1 bundle, `type="litespeed/javascript"` |
| LCP `<img>` (`data-no-lazy="1"`) lazyloaded | no | no |
| Font-fallback `@font-face` (our content-addressed theme.css copy) | merged into the LSCache CSS bundle, rules intact (`size-adjust:87%…`) | same |
| Beacon on an unlearned post, Chrome, **no user interaction** | — | fired, 204 on m and d; page learned and purged |

The CSS bundle is keyed on the source URLs; our copy is content-addressed, so new metrics produce a
new bundle instead of a stale one.

## Lighthouse — mobile, median of 5, cache warm (all `hit` before each state)

| Page | S1 cache | S2 cache + EP | S3 cache + optimizer | S4 cache + optimizer + EP |
|---|---|---|---|---|
| `/` | 93 | 93 | 96 * | 92 |
| `/the-club/` | 90 | 96 | 98 * | 96 |
| `/news/` | 77 | 81 | 95 * | 82 |
| `/team/` | 76 | 84 | 94 * | 84 |
| LCP `/news/` · `/team/` (ms) | 6226 · 6752 | 5026 · 4351 | 3001 · 3077 * | 5026 · 4576 |
| CLS (max) | 0.003 | 0.001 | 0.009 | 0.001 |

\* **S3 measures a broken page.** With JS delayed until interaction, UIkit never runs during the
test: the mobile navigation renders expanded at the top of every page and pushes the content down
(screenshots: [`2026-12-11-lscache-real-shots.jpg`](../../../perf-lab/results/2026-12-11-lscache-real-shots.jpg) (lab workspace, not in this repo), order
S3 team 3 s / final, S4 team 3 s / final, S3 news 3 s / final, S4 news 3 s / final). The LCP element
becomes a heading instead of the hero (`/team/` `<h1>`, `/news/` a text block), so the score rises
while the page a visitor sees before tapping is wrong. Lighthouse never interacts, so it cannot see this.

Reading:

- **Cache only (S1 → S2):** Edge Performance adds 0 / +6 / +4 / +8 points; FCP 1.85 s → 1.35 s;
  LCP −1.2 to −2.4 s on the two image-heavy pages.
- **With the LSCache optimizer in delayed mode (S4):** Edge Performance is what keeps YOOtheme
  rendering correctly; the score matches S2. The optimizer's FCP gain (1.05 s) stays.

## Gaps (what this run did not cover)

- OpenLiteSpeed, not LiteSpeed Enterprise: no ESI, no LSCache crawler run, no QUIC.cloud services
  (critical CSS / UCSS / image optimisation need an account).
- LiteSpeed Cache 7.9.4, not 7.9.5 (cooldown). Hooks used (`litespeed_purge_url`,
  `litespeed_purge_all`, `data-no-defer`, `data-no-optimize`, `data-no-lazy`) are the same in both.
- One site (Greenfield), mobile only, simulated throttling, 5 runs per page and state.
- FlyingPress and WP Rocket remain unverified against the real plugins (commercial).
