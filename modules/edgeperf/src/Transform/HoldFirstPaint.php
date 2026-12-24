<?php

declare(strict_types=1);

namespace EdgePerf\Transform;

use EdgePerf\Html;

/**
 * Opt-in: keeps the browser from painting before the first section's HTML has arrived. A browser may paint
 * while the page is still being parsed; a flex gallery with only its first item received fills the row, then
 * shrinks when the others arrive (perf-lab 2026-12-24: CLS 0.116 → 0.001, first paint about 60 ms later).
 *
 * `<link rel="expect" blocking="render">` releases the paint when the *start tag* of its target is parsed, so
 * the target is the second section: everything before it is complete by then. Browsers without support ignore it.
 */
final class HoldFirstPaint
{
    /** Id given to the target section when it has none. */
    public const ID = 'edgeperf-fold';

    /** A tag with the class `uk-section`, never inside scripts or comments (those are skipped whole). */
    private const SECTION = '#(?:<script\b.*?</script>|<!--.*?-->)(*SKIP)(*FAIL)|<[a-z][a-z0-9-]*\b[^>]*\sclass="(?:[^"]*\s)?uk-section(?:\s[^"]*)?"[^>]*>#is';

    public bool $held = false;

    public function apply(string $html): string
    {
        $main = strpos($html, ' id="tm-main"');
        if ($main === false || preg_match_all(self::SECTION, $html, $sections, PREG_OFFSET_CAPTURE, $main) < 2) {
            return $html; // nothing marks where the first section ends
        }
        [$tag, $at] = $sections[0][1];
        if (preg_match('/\sid="([^"]+)"/i', $tag, $id)) {
            $target = html_entity_decode($id[1], ENT_QUOTES | ENT_HTML5);
        } else {
            $target = self::ID;
            $html = substr_replace($html, (string) preg_replace('/^<([a-z][a-z0-9-]*)/i', '<$1 id="' . self::ID . '"', $tag, 1), $at, strlen($tag));
        }
        $this->held = true;

        return Html::beforeHeadEnd($html, '<link rel="expect" href="#' . rawurlencode($target) . "\" blocking=\"render\">\n");
    }
}
