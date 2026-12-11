<?php

declare(strict_types=1);

namespace EdgePerf\Transform;

/**
 * Opt-in: <link rel=preload as=font> for the Latin subset (unicode-range with U+??, U+0000-00FF, or none)
 * of every @font-face in the page's theme.css. It removed a font-swap layout shift on one lab site (+4…6)
 * and cost −3…5 on another (5 fonts competing with the LCP image), so it is off by default.
 */
final class FontPreload
{
    public int $count = 0;

    /**
     * @param callable(string): ?string $readCss maps the stylesheet URL path to its contents (null = unreadable)
     */
    public function apply(string $html, callable $readCss): string
    {
        if (!preg_match('/<link\b[^>]*\shref="([^"]*\/css\/theme(?:\.\d+)?\.css)(?:\?[^"]*)?"[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $cssPath = (string) parse_url(html_entity_decode($m[1][0]), PHP_URL_PATH);
        $css = $readCss($cssPath);
        if ($css === null || !preg_match_all('/@font-face\s*\{([^}]*)\}/i', $css, $faces)) {
            return $html;
        }
        $links = [];
        foreach ($faces[1] as $face) {
            if (preg_match('/unicode-range:([^;]*)/i', $face, $range) && !preg_match('/u\+\?\?|u\+0+-0*ff\b/i', $range[1])) {
                continue;
            }
            if (!preg_match('/url\(\s*["\']?([^"\')]+\.woff2)["\']?\s*\)/i', $face, $url)) {
                continue;
            }
            $href = $this->resolve($url[1], dirname($cssPath));
            $links[$href] = '<link rel="preload" href="' . htmlspecialchars($href, ENT_QUOTES) . '" as="font" type="font/woff2" crossorigin>';
        }
        $this->count = count($links);

        // Before the stylesheet, so the fetches start as early as the CSS itself.
        return $links === [] ? $html : substr_replace($html, implode("\n", $links) . "\n", $m[0][1], 0);
    }

    private function resolve(string $url, string $base): string
    {
        if (str_starts_with($url, '/') || preg_match('#^https?://#i', $url)) {
            return $url;
        }
        $path = rtrim($base, '/') . '/' . $url;
        do {
            $path = (string) preg_replace('#/(?!\.\./)[^/]+/\.\./#', '/', $path, 1, $n);
        } while ($n > 0);

        return (string) preg_replace('#/\./#', '/', $path);
    }
}
