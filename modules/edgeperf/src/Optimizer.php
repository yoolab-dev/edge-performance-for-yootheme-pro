<?php

declare(strict_types=1);

namespace EdgePerf;

use EdgePerf\Profile\Profile;
use EdgePerf\Transform\DeferScripts;
use EdgePerf\Transform\FontFallback;
use EdgePerf\Transform\FontPreload;
use EdgePerf\Transform\HoldFirstPaint;
use EdgePerf\Transform\LcpImages;
use EdgePerf\Transform\PreinitLayout;

/**
 * Rewrites one front-end page from the learned profile. Safety rule: a page whose layout depends on the
 * header offset is left render-blocking until that offset is known for both viewport classes.
 */
final class Optimizer
{
    /** @var array<string, mixed> what happened, for one structured log line per page */
    public array $report = [];

    /** @var (\Closure(string): ?string)|null stylesheet URL path → contents (font preload only) */
    private readonly ?\Closure $readCss;

    /** @var (\Closure(string, string): ?string)|null (content hash, css) → public URL of a published stylesheet */
    private readonly ?\Closure $publish;

    /**
     * @param (callable(string): ?string)|null $readCss
     * @param (callable(string, string): ?string)|null $publish
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Profile $profile,
        private readonly string $beaconEndpoint,
        ?callable $readCss = null,
        ?callable $publish = null,
    ) {
        $this->readCss = $readCss === null ? null : \Closure::fromCallable($readCss);
        $this->publish = $publish === null ? null : \Closure::fromCallable($publish);
    }

    public function process(string $html, string $path, int $now): string
    {
        if (!$this->isYoothemePage($html)) {
            $this->report = ['skipped' => 'not a YOOtheme page'];

            return $html;
        }
        $usesOffset = PreinitLayout::needsOffset($html);
        $mobile = $this->profile->offset('m');
        $desktop = $this->profile->offset('d');
        $deferable = !$usesOffset || ($mobile !== null && $desktop !== null);
        $this->report = ['defer' => false, 'lcp' => false];

        if ($this->settings->defer && $deferable) {
            $html = $this->defer($html, $mobile ?? 0, $desktop ?? 0);
        } elseif ($this->settings->defer) {
            $this->report['defer_blocked'] = 'header offset not learned yet';
        }

        if ($this->settings->lcp) {
            $lcp = new LcpImages();
            $html = $lcp->apply($html, $this->known($path, 'm'), $this->known($path, 'd'));
            $this->report['lcp'] = $lcp->hinted;
            $this->report['lazied'] = $lcp->lazied;
        }

        if ($this->settings->fontFallback && $this->readCss !== null && $this->publish !== null) {
            $fallback = new FontFallback();
            $html = $fallback->apply($html, $this->profile->fonts(), $this->readCss, $this->publish);
            $this->report['font_fallback'] = $fallback->faces;
        }

        if ($this->settings->fontPreload && $this->readCss !== null) {
            $fonts = new FontPreload();
            $html = $fonts->apply($html, $this->readCss);
            $this->report['fonts'] = $fonts->count;
        }

        if ($this->settings->holdPaint) {
            $hold = new HoldFirstPaint();
            $html = $hold->apply($html);
            $this->report['hold_paint'] = $hold->held;
        }

        $needs = $this->settings->beacon ? $this->profile->needs($path, $usesOffset, $now) : [];
        if (!$this->settings->fontFallback) {
            $needs = array_values(array_filter($needs, static fn(string $n): bool => !str_starts_with($n, 'font:')));
        }
        if ($needs !== []) {
            $html = Html::beforeBodyEnd($html, Beacon::tag($this->beaconEndpoint, $needs));
            $this->report['beacon'] = $needs;
        }

        return $html;
    }

    private function defer(string $html, int $mobile, int $desktop): string
    {
        $defer = new DeferScripts();
        $html = $defer->apply($html);
        if ($defer->deferred === 0) {
            return $html; // nothing render-blocking: no pre-initialisation needed
        }
        $layout = new PreinitLayout();
        $html = $layout->apply($html);
        $css = PreinitLayout::CSS . PreinitLayout::offsetCss($mobile, $desktop);
        $themePath = Html::themeCssPath($html);
        if ($this->readCss !== null && $themePath !== null) {
            $css .= PreinitLayout::marginGapCss(($this->readCss)($themePath) ?? '');
        }
        $html = Html::beforeHeadEnd($html, '<style id="edgeperf-preinit">' . $css . "</style>\n");
        $this->report['defer'] = true;
        $this->report['reordered'] = $defer->reordered;
        $this->report['preinit'] = $layout->stats;

        return $html;
    }

    /** A measured LCP file, or null when unknown or not an image (''). */
    private function known(string $path, string $viewport): ?string
    {
        $file = $this->profile->lcp($path, $viewport);

        return $file === null || $file === '' ? null : $file;
    }

    /** YOOtheme pages carry its UIkit build and the tm-page wrapper; the customizer preview is never touched. */
    private function isYoothemePage(string $html): bool
    {
        return str_contains($html, 'class="tm-page') && (bool) preg_match('#/uikit(?:\.min)?\.js#', $html)
            && !str_contains($html, 'data-preview="diff"'); // printed by YOOtheme only in the customizer
    }
}
