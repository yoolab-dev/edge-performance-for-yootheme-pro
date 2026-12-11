<?php

declare(strict_types=1);

namespace EdgePerf\Transform;

use EdgePerf\Html;

/**
 * Gives JS-sized UIkit components their initialised geometry in the HTML, so the first paint matches the
 * final layout when UIkit is deferred. UIkit later writes the same inline properties itself.
 */
final class PreinitLayout
{
    /**
     * Inline CSS for states only UIkit's JS resolves. Every rule stops matching once UIkit adds its class.
     * Measured on wp-woolberry / wp-greenfield / jm-woolberry (perf-lab experiments 2–3).
     */
    public const CSS
        // Rendered open without their JS class (the mobile dropbar alone pushed #tm-main down 4645 px).
        = '[uk-drop]:not(.uk-drop),[uk-dropdown]:not(.uk-dropdown),[uk-modal]:not(.uk-modal),'
        . '[uk-offcanvas]:not(.uk-offcanvas){display:none}'
        // Icons are 0×0 until the SVG is injected.
        . '[uk-icon]:not(.uk-icon){display:inline-block;width:20px;height:20px;vertical-align:middle}'
        // Every slide is display:none until one gets .uk-active; the LCP image is often a slide.
        . '.uk-slideshow-items:not(:has(>.uk-active))>:first-child{display:block}'
        // A [uk-cover] child of an un-initialised sticky section otherwise covers the whole viewport.
        . '[uk-sticky]:not(.uk-sticky):has(>[uk-cover]){position:relative}';

    /** YOOtheme's mobile/desktop header switch (@m). */
    public const BREAKPOINT_PX = 960;

    /** CSS custom property holding the header offset for `offset-top: true`. */
    public static function offsetCss(int $mobile, int $desktop): string
    {
        return ':root{--edgeperf-offset:' . $mobile . 'px}@media (min-width:' . self::BREAKPOINT_PX
            . 'px){:root{--edgeperf-offset:' . $desktop . 'px}}';
    }

    /** True when the page uses a viewport height that depends on the header offset. */
    public static function needsOffset(string $html): bool
    {
        return (bool) preg_match('/\suk-height-viewport="[^"]*offset-top:\s*true/i', $html);
    }

    /** @var array{grid: int, slideshow: int, height_viewport: int} */
    public array $stats = ['grid' => 0, 'slideshow' => 0, 'height_viewport' => 0];

    public function apply(string $html): string
    {
        return Html::outsideScripts($html, fn(string $chunk): string => $this->heightViewport($this->slideshow($this->grid($chunk))));
    }

    /** UIkit's grid component adds the `uk-grid` class on connect; its gutters depend on it. */
    private function grid(string $html): string
    {
        return (string) preg_replace_callback('/<[a-z][a-z0-9-]*\b[^>]*\suk-grid(?=[\s=>\/])[^>]*>/i', function (array $m): string {
            $tag = $m[0];
            if (preg_match('/\sclass="([^"]*)"/i', $tag, $class)) {
                if (preg_match('/(^|\s)uk-grid(\s|$)/', $class[1])) {
                    return $tag;
                }
                $this->stats['grid']++;

                return (string) preg_replace('/\sclass="/i', ' class="uk-grid ', $tag, 1);
            }
            $this->stats['grid']++;

            return (string) preg_replace('/^<([a-z][a-z0-9-]*)\b/i', '<$1 class="uk-grid"', $tag, 1);
        }, $html);
    }

    /** A slideshow's height comes from its ratio (default 16:9) and min/max height options. */
    private function slideshow(string $html): string
    {
        $offset = 0;
        while (preg_match('/\suk-slideshow(?:="([^"]*)")?(?=[\s>\/])/i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $m[0][1] + strlen($m[0][0]);
            $options = Html::ukOptions($m[1][0] ?? '');
            $ratio = $options['ratio'] ?? '16:9';
            if (!preg_match('/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/', $ratio, $r) || (float) $r[1] <= 0 || (float) $r[2] <= 0) {
                continue; // `ratio: false` or unparseable: UIkit sizes by content
            }
            if (!preg_match('/<[a-z][a-z0-9-]*\b[^>]*\sclass="[^"]*\buk-slideshow-items\b[^"]*"[^>]*>/i', $html, $items, PREG_OFFSET_CAPTURE, $offset)) {
                continue;
            }
            $css = 'aspect-ratio:' . $r[1] . '/' . $r[2];
            foreach (['minheight' => 'min-height', 'maxheight' => 'max-height'] as $option => $property) {
                $px = (int) ($options[$option] ?? 0);
                if ($px > 0) {
                    $css .= ';' . $property . ':' . $px . 'px';
                }
            }
            $new = Html::addStyle($items[0][0], $css);
            $html = substr_replace($html, $new, $items[0][1], strlen($items[0][0]));
            $offset = $items[0][1] + strlen($new);
            $this->stats['slideshow']++;
        }

        return $html;
    }

    /** 100vh minus the header (offset-top) and offset-bottom (number = % of viewport, or "Npx"). */
    private function heightViewport(string $html): string
    {
        return (string) preg_replace_callback('/<[a-z][a-z0-9-]*\b[^>]*\suk-height-viewport(?:="([^"]*)")?[^>]*>/i', function (array $m): string {
            $options = Html::ukOptions($m[1] ?? '');
            $bottom = $options['offset-bottom'] ?? 'false';
            if (isset($options['expand']) || !preg_match('/^(false|\d+(?:\.\d+)?(px)?)$/', $bottom)) {
                return $m[0]; // `true` / selector offsets depend on other elements' heights
            }
            $terms = ['100vh'];
            if (($options['offset-top'] ?? '') === 'true') {
                $terms[] = 'var(--edgeperf-offset)';
            }
            if ($bottom !== 'false') {
                $terms[] = str_ends_with($bottom, 'px') ? $bottom : $bottom . 'vh';
            }
            $value = count($terms) > 1 ? 'calc(' . implode(' - ', $terms) . ')' : '100vh';
            $property = ($options['property'] ?? '') === 'height' ? 'height' : 'min-height';
            $this->stats['height_viewport']++;

            return Html::addStyle($m[0], $property . ':' . $value);
        }, $html);
    }
}
