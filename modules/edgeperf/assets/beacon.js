/* Edge Performance beacon (GPL-2.0-or-later). Measures what the server asked for in data-needs:
 * "lcp:<vc>" = the LCP image file name, "off:<vc>" = the header offset UIkit computed for
 * uk-height-viewport="offset-top: true". vc = viewport class, m (< 960 px) or d. Sends once per page and
 * session with navigator.sendBeacon. No cookies, no identifiers, no user data. */
(function () {
    var s = document.currentScript;
    if (!s || !window.PerformanceObserver || !navigator.sendBeacon || !window.JSON) return;
    var vc = window.innerWidth >= 960 ? 'd' : 'm';
    var needs = (s.getAttribute('data-needs') || '').split(' ');
    var wantLcp = needs.indexOf('lcp:' + vc) > -1;
    var wantOff = needs.indexOf('off:' + vc) > -1;
    if (!wantLcp && !wantOff) return;
    var key = 'edgeperf:' + location.pathname + ':' + vc;
    try { if (sessionStorage.getItem(key)) return; } catch (e) { /* storage disabled: send anyway */ }

    var last = null;
    try {
        new PerformanceObserver(function (list) {
            var entries = list.getEntries();
            last = entries[entries.length - 1];
        }).observe({ type: 'largest-contentful-paint', buffered: true });
    } catch (e) { return; }

    var FILE = /^[A-Za-z0-9._-]{1,150}\.(avif|webp|jpe?g|png|gif|svg)$/;

    // File name of the LCP resource; YOOtheme's image proxy (index.php?yootheme=cache/…) carries it in the query.
    function fileOf(url) {
        if (!url) return '';
        try {
            var u = new URL(url, location.href);
            var name = (u.searchParams.get('yootheme') || u.pathname).split('/').pop();
            return FILE.test(name) ? name : '';
        } catch (e) { return ''; }
    }

    // UIkit writes "min-height: max(0px, -86px + 100vh)" (or height, or "+ 80vh" with offset-bottom).
    function offset() {
        var els = document.querySelectorAll('[uk-height-viewport*="offset-top: true"]');
        for (var i = 0; i < els.length; i++) {
            var m = (els[i].getAttribute('style') || '').match(/-(\d+(?:\.\d+)?)px\s*\+\s*\d+(?:\.\d+)?vh/);
            if (m) return Math.round(parseFloat(m[1]));
        }
        return null;
    }

    var sent = false;
    function send() {
        if (sent) return;
        sent = true;
        var r = { v: 1, path: location.pathname, vc: vc };
        if (wantLcp && last) r.lcp = fileOf(last.url);
        if (wantOff) {
            var o = offset();
            if (o !== null && o <= 400) r.off = o;
        }
        if (r.lcp === undefined && r.off === undefined) return;
        navigator.sendBeacon(s.getAttribute('data-endpoint'), new Blob([JSON.stringify(r)], { type: 'application/json' }));
        try { sessionStorage.setItem(key, '1'); } catch (e) { /* ignore */ }
    }

    // After load, give UIkit (possibly deferred) time to initialise; leave early on page hide.
    function arm() { setTimeout(send, 2500); }
    if (document.readyState === 'complete') arm(); else window.addEventListener('load', arm);
    window.addEventListener('pagehide', send);
})();
