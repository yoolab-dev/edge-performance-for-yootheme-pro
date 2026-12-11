# Security policy

Please report vulnerabilities **privately**, never in a public issue.

- Once the repository is published, use its private vulnerability reporting: "Security" tab, then
  "Report a vulnerability".
- Include the affected version, the CMS, the YOOtheme Pro version, and the steps to reproduce.

You will get an acknowledgement within 7 days. Fixes are released as patch versions and credited
unless you ask otherwise.

## Scope notes

- **Public endpoint:** `POST /wp-json/edgeperf/v1/beacon` accepts anonymous reports, because pages are
  cached and visitors are anonymous. Bodies over 4 KB are rejected; every field is validated against an
  allowlist (viewport class `m|d`, image file name pattern, offset 0–400, path starting with `/`, ≤ 200
  characters, no markup characters). At most 60 reports per minute are stored site-wide.
- **No user data:** no cookies, no IP addresses, no user agents are stored or logged. The beacon uses
  `sessionStorage` only to avoid re-sending in the same browser session.
- **Poisoning:** forged reports can at worst change where lazy-loading starts or the first-paint header
  offset (damped by a median of 5; UIkit rewrites the same inline style on init). They cannot inject
  markup: stored values are validated and escaped on output.
- **Cache purges:** a stored report can purge one cached page, or all pages at most once per 10 minutes,
  so forged reports cannot turn the cache off.
- **Admin actions** (save, reset) require `manage_options` and a nonce (WordPress), or a super user and
  Joomla's CSRF token (Joomla).
- **Joomla endpoint:** `com_ajax` with `plugin=edgeperf`, POST only, same validation and budget; the body
  is read with a hard limit (4 KB + 1 byte).
- **HTML rewriting:** only on front-end GET requests; never in admin, AJAX, REST, feeds or the YOOtheme
  customizer; `<script>` blocks are never modified.
