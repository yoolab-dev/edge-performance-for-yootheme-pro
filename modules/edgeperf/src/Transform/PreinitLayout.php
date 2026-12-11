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

    /**
     * `uk-margin` gives items on the second and later rows the theme's `.uk-margin-small-top`; where a
     * row wraps depends on the viewport, so only CSS can match it before UIkit runs. A row gap of the
     * same size gives a wrapped flex/grid list the same geometry and does nothing when it does not
     * wrap. It stops once UIkit marks the first column; `:where()` keeps it below any theme rule.
     * Only the default option (bare `uk-margin`); empty when the theme's value is missing or ambiguous.
     */
    public static function marginGapCss(string $themeCss): string
    {
        preg_match_all('/(?:^|[{},])\s*\.uk-margin-small-top\s*\{\s*margin-top\s*:\s*([^;}!]+?)\s*(?:!important)?\s*[;}]/', $themeCss, $m);
        $values = array_values(array_unique($m[1]));
        if (count($values) !== 1 || !preg_match('/^\d+(?:\.\d+)?(?:px|rem|em)$/', $values[0])) {
            return '';
        }

        return ':where([uk-margin=""]:not(:has(>.uk-first-column))){row-gap:' . $values[0] . '}';
    }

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

    /** Elements without a closing tag: they never change the nesting depth. */
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /** @var array{grid: int, grid_stack: int, slideshow: int, height_viewport: int} */
    public array $stats = ['grid' => 0, 'grid_stack' => 0, 'slideshow' => 0, 'height_viewport' => 0];

    public function apply(string $html): string
    {
        return Html::outsideScripts($html, fn(string $chunk): string => $this->heightViewport($this->slideshow($this->stackedGrid($this->grid($chunk)))));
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

    /**
     * A grid whose items are all full width at every viewport (`uk-child-width-1-1` and nothing
     * responsive) is always one column. UIkit then adds `uk-grid-stack` to the grid, the first-column
     * class to every item and the margin class to items 2…n; the theme gives those a top margin, so
     * without them every item moves down when UIkit runs (measured: 10…110 px on greenfield /match/).
     * Anything UIkit decides from measured positions is left alone: masonry/parallax grids, items
     * with their own width, hidden or breakpoint-visible items, and grids not closed inside this chunk.
     */
    private function stackedGrid(string $html): string
    {
        $offset = 0;
        while (preg_match('/<[a-z][a-z0-9-]*\b[^>]*\suk-grid(?:="([^"]*)")?(?=[\s>\/])[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $open = $m[0][0];
            $start = $m[0][1];
            $offset = $start + strlen($open);
            $options = Html::ukOptions($m[1][0] ?? '');
            $marginClass = $options['margin'] ?? 'uk-grid-margin';
            $firstClass = $options['first-column'] ?? $options['firstcolumn'] ?? 'uk-first-column';
            $classes = self::classes($open);
            if (!in_array('uk-child-width-1-1', $classes, true)
                || preg_grep('/^uk-child-width-(?!1-1$)/', $classes) !== []
                || in_array('uk-grid-stack', $classes, true)
                || self::isOn($options['masonry'] ?? 'false') || self::isOn($options['parallax'] ?? '0')
                || !preg_match('/^[a-z][a-z0-9-]*$/', $marginClass) || !preg_match('/^[a-z][a-z0-9-]*$/', $firstClass)) {
                continue;
            }
            $items = self::childTags($html, $offset);
            if ($items === null || count($items) < 2) {
                continue;
            }
            // The builder repeats the grid's own visibility class on every column (uk-visible@s on both):
            // those items show and hide with the grid, so the rows stay predictable. Any other
            // visibility class on an item changes which items UIkit counts.
            $gridVisibility = self::visibility($classes);
            foreach ($items as [$tag]) {
                $itemClasses = self::classes($tag);
                if (preg_grep('/^uk-width-(?!1-1$)/', $itemClasses) !== []
                    || array_diff(self::visibility($itemClasses), $gridVisibility) !== []
                    || preg_match('/\shidden(?=[\s=>\/])|display\s*:\s*none/i', $tag)) {
                    continue 2;
                }
            }
            // Rewrite from the last item back, so earlier offsets stay valid; the grid tag comes last.
            foreach (array_reverse($items, true) as $i => [$tag, $at]) {
                $html = substr_replace($html, self::addClasses($tag, $i === 0 ? [$firstClass] : [$firstClass, $marginClass]), $at, strlen($tag));
            }
            $html = substr_replace($html, self::addClasses($open, ['uk-grid-stack']), $start, strlen($open));
            $this->stats['grid_stack']++;
        }

        return $html;
    }

    /**
     * Opening tags of the direct children of the element whose opening tag ends at $from, with their
     * offsets; null when the element does not close inside $html (it spans a script, or is malformed).
     *
     * @return list<array{0: string, 1: int}>|null
     */
    private static function childTags(string $html, int $from): ?array
    {
        $depth = 0;
        $items = [];
        $offset = $from;
        while (preg_match('/<!--.*?-->|<(\/?)([a-z][a-z0-9-]*)\b[^>]*>/is', $html, $t, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $t[0][1] + strlen($t[0][0]);
            if (!isset($t[2])) {
                continue; // comment
            }
            $name = strtolower($t[2][0]);
            if ($t[1][0] === '/') {
                if ($depth === 0) {
                    return $items;
                }
                $depth--;
                continue;
            }
            if ($depth === 0) {
                $items[] = [$t[0][0], $t[0][1]];
            }
            if (!in_array($name, self::VOID, true) && !str_ends_with($t[0][0], '/>')) {
                $depth++;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function classes(string $tag): array
    {
        return preg_match('/\sclass="([^"]*)"/i', $tag, $c) ? array_values(array_filter(preg_split('/\s+/', $c[1]) ?: [])) : [];
    }

    /** @param list<string> $add */
    private static function addClasses(string $tag, array $add): string
    {
        $add = array_values(array_diff($add, self::classes($tag)));
        if ($add === []) {
            return $tag;
        }
        if (preg_match('/\sclass="/i', $tag)) {
            return (string) preg_replace('/(\sclass="[^"]*)"/i', '$1 ' . implode(' ', $add) . '"', $tag, 1);
        }

        return (string) preg_replace('/^<([a-z][a-z0-9-]*)\b/i', '<$1 class="' . implode(' ', $add) . '"', $tag, 1);
    }

    /**
     * @param list<string> $classes
     * @return list<string>
     */
    private static function visibility(array $classes): array
    {
        return array_values(array_filter($classes, static fn(string $c): bool => (bool) preg_match('/^uk-(hidden|visible|invisible)/', $c)));
    }

    private static function isOn(string $value): bool
    {
        return !in_array(strtolower(trim($value)), ['', 'false', '0'], true);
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
