<?php

declare(strict_types=1);

namespace EdgePerf\Transform;

use EdgePerf\Html;

/**
 * Loading hints driven by the *measured* LCP image (file name reported by visitors' browsers):
 * - the mobile LCP gets fetchpriority=high + loading=eager; YOOtheme's own guess loses its hint
 *   (it marks the first layout image, which is not always the LCP);
 * - a uk-img background (URL only in data-sources until UIkit runs) gets <link rel=preload as=image>;
 * - every <img> after the later of the mobile/desktop LCP elements gets loading=lazy. In the lab this
 *   removed 1.1–1.2 MB of below-the-fold downloads competing with the LCP image (experiment 4).
 */
final class LcpImages
{
    public bool $hinted = false;

    public int $yoothemeHintsDropped = 0;

    public int $lazied = 0;

    public string $preload = '';

    public function apply(string $html, ?string $mobile, ?string $desktop): string
    {
        $body = stripos($html, '<body');
        if ($body === false) {
            return $html;
        }
        $mobileTag = $mobile ? $this->find($html, $mobile, $body) : null;
        $desktopTag = $desktop ? $this->find($html, $desktop, $body) : null;

        if ($mobileTag !== null) {
            $html = substr($html, 0, $body) . Html::outsideScripts(substr($html, $body), function (string $chunk): string {
                return (string) preg_replace_callback('/(<img\b[^>]*?)\sfetchpriority="high"/i', function (array $m): string {
                    $this->yoothemeHintsDropped++;

                    return $m[1];
                }, $chunk);
            });
            $mobileTag = $this->find($html, (string) $mobile, $body); // offsets moved
            $html = $this->hint($html, (string) $mobile, $mobileTag);
            $desktopTag = $desktop ? $this->find($html, $desktop, $body) : null;
            $mobileTag = $this->find($html, (string) $mobile, $body);
        }

        $ends = array_filter([$mobileTag['end'] ?? null, $desktopTag['end'] ?? null], 'is_int');
        if ($ends === []) {
            return $html;
        }
        $from = max($ends);

        return substr($html, 0, $from) . Html::outsideScripts(substr($html, $from), fn(string $chunk): string => $this->lazy($chunk));
    }

    /**
     * Locates the element whose markup references $file (src, srcset, data-src, data-sources), outside
     * scripts. For <picture><source>, the hint target is the picture's <img>.
     *
     * @return array{start: int, end: int, tag: string}|null
     */
    private function find(string $html, string $file, int $from): ?array
    {
        $needle = '/' . $file;
        while (($at = strpos($html, $needle, $from)) !== false) {
            $from = $at + 1;
            $start = strrpos(substr($html, 0, $at), '<');
            $end = strpos($html, '>', $at);
            if ($start === false || $end === false || $this->insideScript($html, $at)) {
                continue;
            }
            $tag = substr($html, $start, $end - $start + 1);
            if (str_contains(substr($tag, 1), '<')) {
                continue; // the match was in text, not inside a tag
            }
            if (preg_match('/^<source\b/i', $tag)) {
                $img = stripos($html, '<img', $end);
                $close = stripos($html, '</picture>', $end);
                if ($img === false || ($close !== false && $close < $img)) {
                    return null;
                }
                $imgEnd = (int) strpos($html, '>', $img);

                return ['start' => $img, 'end' => $imgEnd + 1, 'tag' => substr($html, $img, $imgEnd - $img + 1)];
            }

            return ['start' => $start, 'end' => $end + 1, 'tag' => $tag];
        }

        return null;
    }

    private function insideScript(string $html, int $at): bool
    {
        $open = strripos(substr($html, 0, $at), '<script');
        if ($open === false) {
            return false;
        }
        $close = stripos($html, '</script>', $open);

        return $close !== false && $close > $at;
    }

    /** @param array{start: int, end: int, tag: string}|null $target */
    private function hint(string $html, string $file, ?array $target): string
    {
        if ($target === null) {
            return $html;
        }
        $tag = $target['tag'];
        if (preg_match('/^<img\b/i', $tag)) {
            $new = (string) preg_replace('/\s(?:loading|fetchpriority)="[^"]*"/i', '', $tag);
            $new = (string) preg_replace('/^<img\b/i', '<img fetchpriority="high" loading="eager" data-no-lazy="1"', $new, 1);
            $this->hinted = true;

            return substr_replace($html, $new, $target['start'], strlen($tag));
        }
        if (preg_match('/\sdata-sources="([^"]*)"/i', $tag, $ds)) {
            $sources = json_decode(html_entity_decode($ds[1], ENT_QUOTES | ENT_HTML5), true);
            foreach (is_array($sources) ? $sources : [] as $source) {
                if (!is_array($source) || !is_string($source['srcset'] ?? null) || !str_contains($source['srcset'], '/' . $file)) {
                    continue;
                }
                $sizes = is_string($source['sizes'] ?? null) ? $source['sizes'] : '100vw';
                $this->preload = '<link rel="preload" as="image" fetchpriority="high" imagesrcset="'
                    . htmlspecialchars($source['srcset'], ENT_QUOTES) . '" imagesizes="' . htmlspecialchars($sizes, ENT_QUOTES) . '"'
                    . (is_string($source['type'] ?? null) ? ' type="' . htmlspecialchars($source['type'], ENT_QUOTES) . '"' : '')
                    . ">\n";
                $this->hinted = true;

                return Html::beforeHeadEnd($html, $this->preload);
            }
        }

        return $html;
    }

    private function lazy(string $html): string
    {
        return (string) preg_replace_callback('/<img\b[^>]*>/i', function (array $m): string {
            if (preg_match('/\sloading="lazy"/i', $m[0])) {
                return $m[0];
            }
            $this->lazied++;
            $tag = (string) preg_replace('/\s(?:loading|fetchpriority)="[^"]*"/i', '', $m[0]);

            return (string) preg_replace('/^<img\b/i', '<img loading="lazy"', $tag, 1);
        }, $html);
    }
}
