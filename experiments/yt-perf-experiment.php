<?php
/**
 * Plugin Name: YT Perf — experiment
 * Description: Experimental YOOtheme Pro performance tweaks for local benchmarking. Inactive unless the
 *              request carries ?ytperf=<modules>, so the same origin serves the baseline and each variant.
 * Version:     0.0.1-experiment
 * License:     GPL-2.0-or-later
 *
 * Modules (comma separated, e.g. ?ytperf=defer,preinit):
 *   defer  Add `defer` to YOOtheme's front-end UIkit, UIkit icons, theme.js and custom.js. YOOtheme only
 *          defers them inside the customizer (LoadUIkitScript on customizer.init); the public site gets
 *          plain blocking <script> tags from LoadThemeHead on theme.head.
 *   fonts  Serve a copy of theme.css whose @font-face rules carry `font-display: swap`. The copy is
 *          written next to theme.css so its relative url() paths keep working, and is keyed by the
 *          original file's mtime so a style recompile produces a fresh copy.
 *   lcpmap Priority hints for the page's *measured* LCP image, read from lcp-map.json next to this file
 *          ({"host/path": "<basename of the LCP image URL>"}), standing in for a field beacon that reports
 *          the LCP element per page. <img>: loading=eager + fetchpriority=high. uk-img background (URL only
 *          in data-sources until JS runs): <link rel=preload as=image imagesrcset imagesizes fetchpriority=high>.
 *   lazy   loading="lazy" on every <img> after the learned LCP image (needs an lcp-map.json entry). In the lab
 *          1.1–1.2 MB of below-the-fold images and 0.7 MB of hidden slideshow slides were fetched eagerly,
 *          competing with the LCP image for bandwidth; display:none does not stop an eager image.
 *   lcp    Make the first images of the main content eager, and give the first one fetchpriority=high
 *          (HTML heuristic; the real plugin will read the layout JSON instead).
 *   preinit  Inline CSS that gives un-initialised UIkit components their initialised geometry (see PREINIT_CSS).
 *   preload  <link rel=preload> for the Latin subset (unicode-range with U+??, or none) of every @font-face in
 *          the page's theme.css. Once UIkit is deferred the first paint comes earlier, often before the web
 *          fonts; text then reflows when they arrive (CLS 0.11 on wp-greenfield /news/, also on the original
 *          page when fonts are slow).
 *   layout   Server-side "pre-initialisation" of JS-sized UIkit components, so the first paint already
 *          has their final geometry when UIkit is deferred:
 *            - [uk-grid] gets the `uk-grid` class (UIkit's grid component adds it on connect);
 *            - [uk-slideshow] items get aspect-ratio / min-height / max-height from the component options
 *              (UIkit default ratio 16:9);
 *            - [uk-height-viewport] gets min-height: 100vh, minus the header for `offset-top: true`.
 *          The header offset comes from HEADER_OFFSETS (measured by hand per lab site, mobile / desktop
 *          header split at @m = 960 px) via the --ytperf-offset custom property; the real plugin must
 *          measure it per breakpoint. `property: height` sets height instead of min-height, like UIkit.
 *
 * Install in a LAB copy only, never in production:
 *   WordPress  wp-content/mu-plugins/yt-perf-experiment.php
 *   Joomla     templates/ytperf/{template_bootstrap.php (from joomla/), yt-perf-experiment.php}
 */

declare(strict_types=1);

namespace YtPerfExperiment;

use YOOtheme\Event;
use YOOtheme\View\MetadataObject;

const MODULES = ['defer', 'preinit', 'layout', 'preload', 'lcpmap', 'lazy', 'fonts', 'lcp'];
/** Header height in px [below 960 px, from 960 px], keyed by HTTP host (lab sites; measured with JS on). */
const HEADER_OFFSETS = ['localhost:8354' => [80, 80], 'localhost:8350' => [86, 98], 'localhost:8357' => [81, 81]];

function offset_css(): string
{
    [$mobile, $desktop] = HEADER_OFFSETS[$_SERVER['HTTP_HOST'] ?? ''] ?? [80, 80];
    return ':root{--ytperf-offset:' . (int) $mobile . 'px}@media (min-width:960px){:root{--ytperf-offset:' . (int) $desktop . 'px}}';
}

/**
 * preinit: UIkit's CSS hides drops/modals/offcanvas only through classes that its JS adds
 * (.uk-drop, .uk-modal, ...). Until UIkit runs, e.g. the mobile menu dropbar renders fully open
 * (4645 px on wp-woolberry) and pushes #tm-main down. When UIkit is deferred that state gets painted,
 * which shows up as CLS ~0.98. Hide the un-initialised components with attribute selectors.
 */
const PREINIT_CSS = '[uk-drop]:not(.uk-drop),[uk-dropdown]:not(.uk-dropdown),[uk-modal]:not(.uk-modal),'
    . '[uk-offcanvas]:not(.uk-offcanvas){display:none}[uk-icon]:not(.uk-icon){display:inline-block;width:20px;height:20px;vertical-align:middle}.uk-slideshow-items:not(:has(>.uk-active))>:first-child{display:block}'
    // A [uk-cover] video/img is absolutely positioned; inside a section with uk-sticky its containing block
    // only exists once UIkit sets position: sticky. Before that it covers the whole viewport.
    . '[uk-sticky]:not(.uk-sticky):has(>[uk-cover]){position:relative}';
const DEFER_SCRIPTS = ['script:theme-uikit', 'script:theme-uikit-icons', 'script:theme', 'script:theme-custom'];

/** @return list<string> Enabled modules for this request (allowlisted). */
function modules(): array
{
    static $enabled = null;
    if ($enabled !== null) {
        return $enabled;
    }
    $raw = isset($_GET['ytperf']) && is_string($_GET['ytperf']) ? $_GET['ytperf'] : '';
    $asked = array_map('trim', explode(',', strtolower($raw)));
    return $enabled = array_values(array_intersect(MODULES, $asked));
}

function enabled(string $module): bool
{
    return in_array($module, modules(), true);
}

function log_event(string $event, array $fields = []): void
{
    // One structured line per event; no request data beyond the module list is logged.
    error_log('ytperf ' . json_encode(['event' => $event, 'modules' => modules()] + $fields, JSON_UNESCAPED_SLASHES));
}

/** Returns the URL/path of a theme.css copy with font-display: swap, creating it if needed. */
function swap_font_display(string $href): string
{
    $path = parse_url($href, PHP_URL_PATH);
    if (!is_string($path) || !str_ends_with($path, '.css')) {
        return $href;
    }
    $root = defined('ABSPATH') ? ABSPATH : (defined('JPATH_ROOT') ? JPATH_ROOT : '');
    $file = rtrim((string) $root, '/') . $path;
    if (!is_file($file)) {
        // YOOtheme passes theme-relative paths (e.g. ~theme/css/theme.css) through File::find, which
        // resolves to an absolute filesystem path.
        $file = $path;
    }
    if (!is_file($file) || !is_readable($file)) {
        log_event('fonts.skip', ['reason' => 'unreadable', 'href' => $href]);
        return $href;
    }
    $copy = preg_replace('/\.css$/', '.ytperf-' . filemtime($file) . '.css', $file);
    if (!is_file($copy)) {
        $css = (string) file_get_contents($file);
        $count = 0;
        $css = preg_replace_callback('/@font-face\s*\{([^}]*)\}/', static function (array $m) use (&$count): string {
            if (stripos($m[1], 'font-display') !== false) {
                return $m[0];
            }
            $count++;
            return '@font-face{font-display:swap;' . $m[1] . '}';
        }, $css);
        if (@file_put_contents($copy, $css, LOCK_EX) === false) {
            log_event('fonts.skip', ['reason' => 'unwritable', 'copy' => basename($copy)]);
            return $href;
        }
        log_event('fonts.copy', ['copy' => basename($copy), 'font_faces' => $count]);
    }
    return preg_replace('/\.css$/', '.ytperf-' . filemtime($file) . '.css', $href);
}

/** @param MetadataObject $meta */
function on_metadata($meta)
{
    if (enabled('defer') && in_array($meta->name, DEFER_SCRIPTS, true) && $meta->src) {
        $meta = $meta->withAttribute('defer', true);
    }
    if (enabled('fonts') && $meta->name === 'style:theme' && $meta->href) {
        $meta = $meta->withAttribute('href', swap_font_display((string) $meta->href));
    }
    return $meta;
}

/** Eager-load the first images of the main content; fetchpriority=high on the first one. */
function prioritise_lcp(string $html): string
{
    $start = strpos($html, 'id="tm-main"');
    if ($start === false) {
        return $html;
    }
    $changed = 0;
    $offset = $start;
    while ($changed < 3 && preg_match('/<img\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
        [$tag, $pos] = $m[0];
        $new = preg_replace('/\sloading="lazy"/i', ' loading="eager"', $tag);
        if ($changed === 0 && stripos($new, 'fetchpriority=') === false) {
            $new = preg_replace('/^<img\b/i', '<img fetchpriority="high"', $new);
        }
        $html = substr_replace($html, $new, $pos, strlen($tag));
        $offset = $pos + strlen($new);
        $changed++;
    }
    return $html;
}

/** Parses UIkit component options ("key: value; key2: value2") into a lower-cased map. */
function uk_options(string $raw): array
{
    $out = [];
    foreach (explode(';', html_entity_decode($raw, ENT_QUOTES)) as $pair) {
        if (str_contains($pair, ':')) {
            [$k, $v] = array_map('trim', explode(':', $pair, 2));
            $out[strtolower($k)] = $v;
        }
    }
    return $out;
}

/** Appends CSS declarations to a start tag's style attribute (creating it if missing). */
function add_style(string $tag, string $css): string
{
    if (preg_match('/\sstyle="([^"]*)"/i', $tag)) {
        return preg_replace_callback('/\sstyle="([^"]*)"/i', static fn (array $m): string => ' style="' . rtrim($m[1], '; ') . ';' . $css . '"', $tag, 1);
    }
    return preg_replace('/^<([a-z0-9]+)\b/i', '<$1 style="' . $css . '"', $tag, 1);
}

/** Server-side pre-initialisation of JS-sized UIkit components (module `layout`). */
function preinit_layout(string $html): string
{
    $stats = ['grid' => 0, 'slideshow' => 0, 'height_viewport' => 0];

    // [uk-grid] → add class uk-grid. Matches the attribute itself, not uk-grid-* classes or attributes.
    $html = preg_replace_callback('/<[a-z0-9]+\b[^>]*\suk-grid(?=[\s=>\/])[^>]*>/i', static function (array $m) use (&$stats): string {
        $tag = $m[0];
        if (preg_match('/\sclass="([^"]*)"/i', $tag, $c)) {
            if (preg_match('/(^|\s)uk-grid(\s|$)/', $c[1])) {
                return $tag;
            }
            $stats['grid']++;
            return preg_replace('/\sclass="/i', ' class="uk-grid ', $tag, 1);
        }
        $stats['grid']++;
        return preg_replace('/^<([a-z0-9]+)\b/i', '<$1 class="uk-grid"', $tag, 1);
    }, $html);

    // [uk-slideshow] → geometry on the following .uk-slideshow-items.
    $offset = 0;
    while (preg_match('/\suk-slideshow(?:="([^"]*)")?(?=[\s>])/i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
        $opts = uk_options($m[1][0] ?? '');
        $offset = $m[0][1] + strlen($m[0][0]);
        if (($opts['ratio'] ?? '') === 'false') {
            continue;
        }
        [$w, $h] = array_map('intval', explode(':', $opts['ratio'] ?? '16:9') + [1 => 9]);
        if ($w <= 0 || $h <= 0 || !preg_match('/<[a-z]+\b[^>]*class="[^"]*\buk-slideshow-items\b[^"]*"[^>]*>/i', $html, $items, PREG_OFFSET_CAPTURE, $offset)) {
            continue;
        }
        $css = "aspect-ratio:{$w}/{$h}";
        if (isset($opts['minheight']) && (int) $opts['minheight'] > 0) {
            $css .= ';min-height:' . (int) $opts['minheight'] . 'px';
        }
        if (isset($opts['maxheight']) && (int) $opts['maxheight'] > 0) {
            $css .= ';max-height:' . (int) $opts['maxheight'] . 'px';
        }
        $new = add_style($items[0][0], $css);
        $html = substr_replace($html, $new, $items[0][1], strlen($items[0][0]));
        $offset = $items[0][1] + strlen($new);
        $stats['slideshow']++;
    }

    // [uk-height-viewport] → min-height (offset-top: true subtracts the header).
    $html = preg_replace_callback('/<[a-z0-9]+\b[^>]*\suk-height-viewport(?:="([^"]*)")?[^>]*>/i', static function (array $m) use (&$stats): string {
        $opts = uk_options($m[1] ?? '');
        // offset-bottom: a bare number is a percentage of the viewport, "Npx" is pixels;
        // `true` / selectors (height of following elements) and `expand` are not modelled here.
        $bottom = $opts['offset-bottom'] ?? 'false';
        if (isset($opts['expand']) || !preg_match('/^(false|\d+(?:\.\d+)?(px)?)$/', $bottom)) {
            return $m[0];
        }
        $terms = ['100vh'];
        if (($opts['offset-top'] ?? '') === 'true') {
            $terms[] = 'var(--ytperf-offset)';
        }
        if ($bottom !== 'false') {
            $terms[] = str_ends_with($bottom, 'px') ? $bottom : $bottom . 'vh';
        }
        $value = count($terms) > 1 ? 'calc(' . implode(' - ', $terms) . ')' : '100vh';
        $property = ($opts['property'] ?? '') === 'height' ? 'height' : 'min-height';
        $stats['height_viewport']++;
        return add_style($m[0], $property . ':' . $value);
    }, $html);

    log_event('layout.preinit', $stats);
    return $html;
}

/** Preload links for the Latin web-font subsets referenced by the page's theme.css. */
function preload_fonts(string $html): string
{
    if (!preg_match('/<link\b[^>]*href="([^"]*\/css\/theme(?:\.\d+)?\.css)(?:\?[^"]*)?"[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        log_event('preload.skip', ['reason' => 'no theme.css link']);
        return $html;
    }
    $cssUrl = html_entity_decode($m[1][0]);
    $cssPath = (string) parse_url($cssUrl, PHP_URL_PATH);
    $root = defined('ABSPATH') ? ABSPATH : (defined('JPATH_ROOT') ? JPATH_ROOT : '');
    $file = rtrim((string) $root, '/') . $cssPath;
    if (!is_file($file) || !is_readable($file)) {
        log_event('preload.skip', ['reason' => 'unreadable', 'path' => $cssPath]);
        return $html;
    }
    preg_match_all('/@font-face\s*\{([^}]*)\}/i', (string) file_get_contents($file), $faces);
    $links = [];
    foreach ($faces[1] as $face) {
        if (preg_match('/unicode-range:([^;]*)/i', $face, $range) && stripos($range[1], 'u+??') === false
            && stripos($range[1], 'u+0000-00ff') === false && stripos($range[1], 'u+0-ff') === false) {
            continue;
        }
        if (!preg_match('/url\(\s*["\']?([^"\')]+\.woff2)["\']?\s*\)/i', $face, $url)) {
            continue;
        }
        $href = str_starts_with($url[1], '/') || preg_match('#^https?://#', $url[1]) ? $url[1] : dirname($cssPath) . '/' . $url[1];
        // Normalise "dir/../fonts/x.woff2".
        while (preg_match('#/[^/]+/\.\./#', $href)) {
            $href = preg_replace('#/[^/]+/\.\./#', '/', $href, 1);
        }
        $links[$href] = '<link rel="preload" href="' . htmlspecialchars($href, ENT_QUOTES) . '" as="font" type="font/woff2" crossorigin>';
    }
    log_event('preload.fonts', ['count' => count($links)]);
    // Before the stylesheet, so the fetches start as early as the CSS itself.
    return $links ? substr_replace($html, implode("\n", $links) . "\n", $m[0][1], 0) : $html;
}

/**
 * defer: module scripts (type="module") and defer scripts share one queue that runs in document order.
 * YOOtheme prints some modules (e.g. newsletter.js, search.js on Joomla) before UIkit; once UIkit is deferred
 * they would run first and fail on UIkit.util. Move the deferred UIkit/theme tags in front of the first module
 * script that precedes them, keeping their relative order.
 */
function order_deferred_scripts(string $html): string
{
    $pattern = '#<script\b[^>]*\bsrc="[^"]*/(?:uikit(?:-icons[^"/]*)?\.min\.js|theme\.js|custom\.js)(?:\?[^"]*)?"[^>]*\bdefer\b[^>]*>\s*</script>\s*#i';
    if (!preg_match_all($pattern, $html, $tags, PREG_OFFSET_CAPTURE)
        || !preg_match('#<script\b[^>]*\btype="module"[^>]*>#i', $html, $module, PREG_OFFSET_CAPTURE)
        || $module[0][1] > $tags[0][0][1]) {
        return $html;
    }
    foreach (array_reverse($tags[0]) as [$tag, $at]) {
        $html = substr_replace($html, '', $at, strlen($tag));
    }
    $moved = implode('', array_column($tags[0], 0));
    log_event('defer.reorder', ['moved' => count($tags[0])]);
    return substr_replace($html, $moved, $module[0][1], 0);
}

/** lcpmap: hints for the learned LCP image of this URL (see the module docblock). */
function apply_lcp_map(string $html): string
{
    static $map = null;
    $map ??= json_decode((string) @file_get_contents(__DIR__ . '/lcp-map.json'), true) ?: [];
    $page = ($_SERVER['HTTP_HOST'] ?? '') . (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $key = $map[$page] ?? null;
    $body = stripos($html, '<body');
    $at = is_string($key) && $body !== false ? strpos($html, $key, $body) : false;
    if ($at === false) {
        log_event('lcpmap.skip', ['reason' => $key ? 'not in html' : 'no entry']);
        return $html;
    }
    // YOOtheme marks its own guess (first layout image) fetchpriority=high; when we know the real LCP,
    // a second "high" only competes for bandwidth, so drop YOOtheme's hint first.
    $dropped = 0;
    $html = substr($html, 0, $body) . outside_scripts(substr($html, $body), static function (string $chunk) use (&$dropped): string {
        $out = preg_replace('/(<img\b[^>]*?)\sfetchpriority="high"/i', '$1', $chunk, -1, $n);
        $dropped += $n;
        return $out;
    });
    $at = strpos($html, $key, $body);
    $start = strrpos(substr($html, 0, $at), '<');
    $end = strpos($html, '>', $at);
    $tag = substr($html, $start, $end - $start + 1);

    if (preg_match('/^<source\b/i', $tag)) {
        // <picture><source srcset=…><img …></picture>: hint the <img>, which drives the fetch.
        $start = stripos($html, '<img', $end);
        $end = strpos($html, '>', $start);
        $tag = substr($html, $start, $end - $start + 1);
    }
    if (preg_match('/^<img\b/i', $tag)) {
        $new = preg_replace('/\sloading="lazy"/i', ' loading="eager"', $tag);
        $new = preg_replace('/\sfetchpriority="[^"]*"/i', '', $new);
        $new = preg_replace('/^<img\b/i', '<img fetchpriority="high"', $new);
        log_event('lcpmap.img', ['yootheme_hints_dropped' => $dropped, 'lazy_removed' => $new !== $tag && stripos($tag, 'loading="lazy"') !== false]);
        return substr_replace($html, $new, $start, strlen($tag));
    }
    if (preg_match('/\sdata-sources="([^"]*)"/i', $tag, $ds)) {
        foreach (json_decode(html_entity_decode($ds[1], ENT_QUOTES), true) ?: [] as $source) {
            if (str_contains($source['srcset'] ?? '', $key)) {
                $link = '<link rel="preload" as="image" fetchpriority="high" imagesrcset="' . htmlspecialchars($source['srcset'], ENT_QUOTES)
                    . '" imagesizes="' . htmlspecialchars($source['sizes'] ?? '100vw', ENT_QUOTES) . '"'
                    . (isset($source['type']) ? ' type="' . htmlspecialchars($source['type'], ENT_QUOTES) . '"' : '') . ">\n";
                log_event('lcpmap.background', []);
                return preg_replace('/<\/head>/i', $link . '</head>', $html, 1);
            }
        }
    }
    log_event('lcpmap.skip', ['reason' => 'unsupported element']);
    return $html;
}

/**
 * Applies $fn to the HTML outside <script>…</script> blocks only. Plugins embed markup in JS strings
 * (e.g. WooCommerce's variation gallery: <img width=\"600\" …>); rewriting it breaks the script.
 */
function outside_scripts(string $html, callable $fn): string
{
    $parts = preg_split('#(<script\b[^>]*>.*?</script>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            $parts[$i] = $fn($part);
        }
    }
    return implode('', $parts);
}

/** lazy: loading="lazy" on every <img> after the learned LCP image. */
function lazy_after_lcp(string $html): string
{
    static $map = null;
    $map ??= json_decode((string) @file_get_contents(__DIR__ . '/lcp-map.json'), true) ?: [];
    $page = ($_SERVER['HTTP_HOST'] ?? '') . (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $key = $map[$page] ?? null;
    $body = stripos($html, '<body');
    $at = is_string($key) && $body !== false ? strpos($html, $key, $body) : false;
    if ($at === false) {
        log_event('lazy.skip', ['reason' => 'no lcp entry']);
        return $html;
    }
    $from = strpos($html, '>', $at) + 1; // end of the LCP element's tag
    if (preg_match('/^<source\b/i', substr($html, (int) strrpos(substr($html, 0, $at), '<'), 7))) {
        $from = strpos($html, '>', stripos($html, '<img', $from)) + 1; // skip the <img> of the same <picture>
    }
    $count = 0;
    $tail = outside_scripts(substr($html, $from), static fn (string $chunk): string => preg_replace_callback('/<img\b[^>]*>/i', static function (array $m) use (&$count): string {
        if (preg_match('/\sloading="lazy"/i', $m[0])) {
            return $m[0];
        }
        $count++;
        $tag = preg_replace('/\s(loading|fetchpriority)="[^"]*"/i', '', $m[0]);
        return preg_replace('/^<img\b/i', '<img loading="lazy"', $tag);
    }, $chunk));
    log_event('lazy.applied', ['images' => $count]);
    return substr($html, 0, $from) . $tail;
}

/** Inline <style> tags for the enabled modules (printed in <head>). */
function head_css(): string
{
    $out = '';
    if (enabled('preinit')) {
        $out .= '<style id="ytperf-preinit">' . PREINIT_CSS . "</style>\n";
    }
    if (enabled('layout')) {
        $out .= '<style id="ytperf-layout">' . offset_css() . "</style>\n";
    }
    return $out;
}

/** Final-HTML transforms for the enabled modules, plus a marker comment. */
function transform_html(string $html): string
{
    if (enabled('defer')) {
        $html = order_deferred_scripts($html);
    }
    if (enabled('layout')) {
        $html = outside_scripts($html, __NAMESPACE__ . '\\preinit_layout');
    }
    if (enabled('preload')) {
        $html = preload_fonts($html);
    }
    if (enabled('lcpmap')) {
        $html = apply_lcp_map($html);
    }
    if (enabled('lazy')) {
        $html = lazy_after_lcp($html);
    }
    if (enabled('lcp')) {
        $html = prioritise_lcp($html);
    }
    return $html . "\n<!-- ytperf: " . implode(',', modules()) . " -->\n";
}

function register_metadata_listener(): void
{
    // Run after YOOtheme's own metadata.load listeners (LoadThemeVersion uses -10).
    Event::on('metadata.load', __NAMESPACE__ . '\\on_metadata', -50);
}

// WordPress wiring (mu-plugin). Joomla wiring lives in joomla/template_bootstrap.php.
if (function_exists('add_action')) {
    add_action('after_setup_theme', static function (): void {
        if (modules() && class_exists(Event::class) && !is_admin()) {
            register_metadata_listener();
        }
    }, 20);

    add_action('wp_head', static function (): void {
        echo head_css();
    }, 0);

    add_action('template_redirect', static function (): void {
        if (modules()) {
            ob_start(__NAMESPACE__ . '\\transform_html');
        }
    });
}
