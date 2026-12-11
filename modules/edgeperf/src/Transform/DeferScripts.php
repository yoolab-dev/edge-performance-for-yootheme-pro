<?php

declare(strict_types=1);

namespace EdgePerf\Transform;

use EdgePerf\Html;

/**
 * Defers YOOtheme's front-end UIkit, UIkit icons, theme.js and custom.js. YOOtheme defers them only inside
 * the customizer; the public site gets render-blocking tags.
 *
 * Module scripts (type="module") and defer scripts run from one queue in document order. YOOtheme prints
 * some modules (newsletter.js, search.js on Joomla) before UIkit; once UIkit is deferred they would run
 * first and fail on `UIkit.util`. So the deferred tags move in front of the first module that precedes them.
 */
final class DeferScripts
{
    /** File names YOOtheme uses for the scripts that must run in this order. */
    private const PATTERN = '#<script\b(?=[^>]*\bsrc="[^"]*/(?:uikit(?:-icons[^"/]*)?(?:\.min)?\.js|theme\.js|custom\.js)(?:\?[^"]*)?")[^>]*>\s*</script>\s*#i';

    public int $deferred = 0;

    public bool $reordered = false;

    public function apply(string $html): string
    {
        if (!preg_match_all(self::PATTERN, $html, $tags, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $first = $tags[0][0][1];
        // Remove from the end so earlier offsets stay valid.
        foreach (array_reverse($tags[0]) as [$tag, $at]) {
            $html = substr_replace($html, '', $at, strlen($tag));
        }
        $moved = '';
        foreach ($tags[0] as [$tag]) {
            $moved .= $this->withDefer($tag);
        }
        $insertAt = $first;
        if (preg_match('#<script\b[^>]*\btype="module"[^>]*>#i', $html, $module, PREG_OFFSET_CAPTURE) && $module[0][1] < $first) {
            $insertAt = $module[0][1];
            $this->reordered = true;
        }

        return substr_replace($html, $moved, $insertAt, 0);
    }

    private function withDefer(string $tag): string
    {
        if (preg_match('/<script\b[^>]*\s(?:defer|async)(?=[\s>=])/i', $tag)) {
            return $tag;
        }
        $this->deferred++;

        return (string) preg_replace('/^<script\b/i', '<script defer' . Html::KEEP_SCRIPT, $tag, 1);
    }
}
