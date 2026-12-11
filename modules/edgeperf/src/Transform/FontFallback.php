<?php

declare(strict_types=1);

namespace EdgePerf\Transform;

/**
 * Metric-matched fallback fonts (the technique of next/font and Fontaine). While a web font loads, text is
 * laid out with a local font (Arial) scaled by size-adjust and given the web font's ascent/descent, so it
 * takes the same space; the swap then moves nothing. No extra download.
 *
 * Lab: font-swap CLS 0.1118 → 0.0000 on wp-greenfield /news/ (fonts delayed 800 ms), no change elsewhere.
 * Metrics come from visitors' desktop browsers (canvas measurements, see beacon.js). Android has no Arial:
 * there `local()` fails and the browser falls through to the theme's own stack, i.e. today's behaviour.
 *
 * The page's theme.css is published as a rewritten copy: fallback @font-face rules first, then every
 * `font-family` that names a measured web font gets "<family> Fallback" right after it; relative url()s
 * are made absolute because the copy lives elsewhere.
 */
final class FontFallback
{
    public int $faces = 0;

    public string $href = '';

    /**
     * @param list<array{family: string, weight: string, style: string, size: float, ascent: float, descent: float}> $metrics
     * @param callable(string): ?string $readCss stylesheet URL path → contents
     * @param callable(string, string): ?string $publish (content hash, css) → public URL of the copy, or null
     */
    public function apply(string $html, array $metrics, callable $readCss, callable $publish): string
    {
        if ($metrics === [] || !preg_match('/<link\b[^>]*\shref="([^"]*\/css\/theme(?:\.\d+)?\.css)(\?[^"]*)?"[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $cssPath = (string) parse_url(html_entity_decode($m[1][0]), PHP_URL_PATH);
        $css = $readCss($cssPath);
        if ($css === null) {
            return $html;
        }
        $rewritten = $this->rewrite($css, $metrics, dirname($cssPath));
        if ($rewritten === null) {
            return $html;
        }
        $href = $publish(substr(hash('sha256', $rewritten), 0, 16), $rewritten);
        if ($href === null) {
            return $html;
        }
        $this->href = $href;
        $tag = str_replace($m[1][0] . ($m[2][0] ?? ''), htmlspecialchars($href, ENT_QUOTES), $m[0][0]);

        return substr_replace($html, $tag, $m[0][1], strlen($m[0][0]));
    }

    /**
     * @param list<array{family: string, weight: string, style: string, size: float, ascent: float, descent: float}> $metrics
     */
    public function rewrite(string $css, array $metrics, string $baseDir): ?string
    {
        // Only families the stylesheet itself declares with @font-face (reports cannot add names).
        preg_match_all('/@font-face\s*\{[^}]*font-family:\s*["\']?([^;"\'}]+)["\']?\s*[;}]/i', $css, $declared);
        $declared = array_unique(array_map('trim', $declared[1]));
        $faces = '';
        $families = [];
        foreach ($metrics as $f) {
            if (!in_array($f['family'], $declared, true)) {
                continue;
            }
            $families[$f['family']] = true;
            $faces .= sprintf(
                '@font-face{font-family:"%s Fallback";font-weight:%s;font-style:%s;src:local("Arial"),local("Liberation Sans");'
                . 'size-adjust:%d%%;ascent-override:%d%%;descent-override:%d%%;line-gap-override:0%%}',
                $f['family'],
                $f['weight'],
                $f['style'],
                // Whole percent (under 1 % of a line box): the copy's content hash, and so its file, only
                // changes when the metrics really do (same rounding as Profile::siteFingerprint).
                round($f['size']),
                round($f['ascent']),
                round($f['descent']),
            );
            $this->faces++;
        }
        if ($families === []) {
            return null;
        }
        // Rewrite font-family values in rules, never inside @font-face blocks (their descriptor is one name).
        $parts = preg_split('/(@font-face\s*\{[^}]*\})/i', $css, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$css];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue;
            }
            $parts[$i] = (string) preg_replace_callback('/(?<![-\w])font-family:([^;}]+)/i', function (array $m) use ($families): string {
                $stack = $m[1];
                foreach (array_keys($families) as $family) {
                    $quoted = preg_quote($family, '/');
                    $stack = (string) preg_replace('/(?<![\w-])("' . $quoted . '"|\'' . $quoted . '\'|' . $quoted . ')(?=\s*(?:,|!|$))/', '$1,"' . $family . ' Fallback"', $stack, 1);
                }

                return 'font-family:' . $stack;
            }, $part);
        }
        $css = implode('', $parts);

        return $faces . $this->absoluteUrls($css, $baseDir);
    }

    /** url(../fonts/x.woff2) relative to the original stylesheet → /path/fonts/x.woff2. */
    private function absoluteUrls(string $css, string $baseDir): string
    {
        return (string) preg_replace_callback('/url\(\s*(["\']?)(?![a-z][a-z0-9+.-]*:|\/|#)([^"\')]+)\1\s*\)/i', function (array $m) use ($baseDir): string {
            $path = rtrim($baseDir, '/') . '/' . $m[2];
            do {
                $path = (string) preg_replace('#/(?!\.\./)[^/]+/\.\./#', '/', $path, 1, $n);
            } while ($n > 0);

            return 'url(' . $m[1] . str_replace('/./', '/', $path) . $m[1] . ')';
        }, $css);
    }
}
