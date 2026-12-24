<?php

declare(strict_types=1);

namespace EdgePerf;

/** String-level HTML helpers. The plugin rewrites the final page, so it works on any CMS output. */
final class Html
{
    /** The theme stylesheet link (`theme.css`, `theme.1.css`, `theme.1.rtl.css`): group 1 = URL up to `.css`, group 2 = query string. */
    public const THEME_CSS_LINK = '/<link\b[^>]*\shref="([^"]*\/css\/theme(?:\.\d+)?(?:\.rtl)?\.css)(\?[^"]*)?"[^>]*>/i';

    /** URL path of the page's theme stylesheet, or null when the page links none. */
    public static function themeCssPath(string $html): ?string
    {
        return preg_match(self::THEME_CSS_LINK, $html, $m) ? (string) parse_url(html_entity_decode($m[1]), PHP_URL_PATH) : null;
    }

    /**
     * Marks a script as ours so cache plugins' optimisers leave it alone: LiteSpeed Cache skips
     * data-no-defer / data-no-optimize="1", Cloudflare Rocket Loader skips data-cfasync="false",
     * WP Rocket's delay JS is told to skip "data-edgeperf" (filter), FlyingPress by keyword "edgeperf".
     */
    public const KEEP_SCRIPT = ' data-edgeperf data-no-defer="1" data-no-optimize="1" data-cfasync="false"';

    /**
     * Applies $fn to the HTML outside <script>…</script> blocks only. Plugins embed markup in JS strings
     * (WooCommerce's variation gallery holds `<img width=\"600\" …>`); rewriting it breaks the script.
     *
     * @param callable(string): string $fn
     */
    public static function outsideScripts(string $html, callable $fn): string
    {
        $parts = preg_split('#(<script\b[^>]*>.*?</script>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = $fn($part);
            }
        }

        return implode('', $parts);
    }

    /**
     * Parses UIkit component options ("key: value; key2: value2") into a lower-cased key map.
     *
     * @return array<string, string>
     */
    public static function ukOptions(string $raw): array
    {
        $options = [];
        foreach (explode(';', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5)) as $pair) {
            if (!str_contains($pair, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $pair, 2));
            if ($key !== '') {
                $options[strtolower($key)] = $value;
            }
        }

        return $options;
    }

    /** Appends CSS declarations to a start tag's style attribute, creating it when missing. */
    public static function addStyle(string $tag, string $css): string
    {
        if (preg_match('/\sstyle="([^"]*)"/i', $tag, $m, PREG_OFFSET_CAPTURE)) {
            $current = rtrim($m[1][0], "; \t");
            $value = $current === '' ? $css : $current . ';' . $css;

            return substr_replace($tag, ' style="' . $value . '"', $m[0][1], strlen($m[0][0]));
        }

        return (string) preg_replace('/^<([a-z][a-z0-9-]*)\b/i', '<$1 style="' . $css . '"', $tag, 1);
    }

    /** Inserts $snippet right before </head> (or leaves the page unchanged without one). */
    public static function beforeHeadEnd(string $html, string $snippet): string
    {
        $at = stripos($html, '</head>');

        return $at === false ? $html : substr_replace($html, $snippet, $at, 0);
    }

    /** Inserts $snippet right before the last </body> (or leaves the page unchanged without one). */
    public static function beforeBodyEnd(string $html, string $snippet): string
    {
        $at = strripos($html, '</body>');

        return $at === false ? $html : substr_replace($html, $snippet, $at, 0);
    }
}
