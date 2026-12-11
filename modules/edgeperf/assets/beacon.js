/* Edge Performance beacon (GPL-2.0-or-later). Measures what the server asked for in data-needs:
 * "lcp:<vc>" = the LCP image file name, "off:<vc>" = the header offset UIkit computed for
 * uk-height-viewport="offset-top: true", "font:<vc>" = each loaded web font's size/ascent/descent relative to
 * Arial (canvas), for metric-matched fallback fonts. vc = viewport class, m (< 960 px) or d. Sends once per page and
 * session with navigator.sendBeacon. No cookies, no identifiers, no user data. */
(function () {
    var s = document.currentScript;
    if (!s || !window.PerformanceObserver || !navigator.sendBeacon || !window.JSON) return;
    var vc = window.innerWidth >= 960 ? 'd' : 'm';
    var needs = (s.getAttribute('data-needs') || '').split(' ');
    var wantLcp = needs.indexOf('lcp:' + vc) > -1;
    var wantOff = needs.indexOf('off:' + vc) > -1;
    var wantFont = needs.indexOf('font:' + vc) > -1;
    if (!wantLcp && !wantOff && !wantFont) return;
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

    var WEIGHTS = { normal: '400', bold: '700' };
    function round(n) { return Math.round(n * 100) / 100; }

    // Width ratio and vertical metrics of each loaded web font against Arial, at 100px.
    function fonts() {
        var out = [];
        var seen = {};
        var c = document.fonts && document.createElement('canvas').getContext('2d');
        if (!c) return out;
        var sample = 'The quick brown fox jumps over the lazy dog 0123456789 THE QUICK BROWN FOX';
        document.fonts.forEach(function (f) {
            var family = f.family.replace(/["']/g, '');
            var weight = WEIGHTS[f.weight] || String(f.weight);
            var style = f.style;
            var key = family + '|' + weight + '|' + style;
            if (f.status !== 'loaded' || seen[key] || out.length >= 16) return;
            if (!/^[A-Za-z0-9 _-]{1,60}$/.test(family) || !/^[1-9]00$/.test(weight) || (style !== 'normal' && style !== 'italic')) return;
            seen[key] = 1;
            c.font = style + ' ' + weight + ' 100px "' + family + '"';
            var web = c.measureText(sample);
            c.font = style + ' ' + weight + ' 100px Arial';
            var fallback = c.measureText(sample);
            var size = fallback.width ? web.width / fallback.width : 0;
            if (size < 0.3 || size > 3 || !web.fontBoundingBoxAscent) return;
            out.push({ f: family, w: weight, s: style, sa: round(size * 100), a: round(web.fontBoundingBoxAscent / size), d: round(web.fontBoundingBoxDescent / size) });
        });
        return out;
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
        if (wantFont) {
            var f = fonts();
            if (f.length) r.fonts = f;
        }
        if (r.lcp === undefined && r.off === undefined && r.fonts === undefined) return;
        navigator.sendBeacon(s.getAttribute('data-endpoint'), new Blob([JSON.stringify(r)], { type: 'application/json' }));
        try { sessionStorage.setItem(key, '1'); } catch (e) { /* ignore */ }
    }

    // After load, give UIkit (possibly deferred) time to initialise; leave early on page hide.
    function arm() { setTimeout(send, 2500); }
    if (document.readyState === 'complete') arm(); else window.addEventListener('load', arm);
    window.addEventListener('pagehide', send);
})();
