<?php

declare(strict_types=1);

namespace EdgePerf\Joomla\Field;

use EdgePerf\Joomla\PageCache;
use EdgePerf\Joomla\Site;
use EdgePerf\Joomla\Store;
use EdgePerf\Profile\BeaconReport;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/**
 * Plugin options field: what visits have taught the site, and a reset. The button submits the options
 * form (which carries Joomla's CSRF token) to com_ajax via `formaction`; onAjaxEdgeperf handles it.
 */
final class LearnedField extends FormField
{
    /** @var string */
    protected $type = 'Learned';

    private const SHOWN_PAGES = 50;

    protected function getInput(): string
    {
        $container = Factory::getContainer();
        $store = new Store($container->get(DatabaseInterface::class));
        $p = (new Site($store, new PageCache($store, $container->get(CacheControllerFactoryInterface::class), false)))->profile();

        $rows = '';
        foreach (BeaconReport::VIEWPORTS as $vc) {
            $offset = $p->offset($vc);
            $rows .= self::row('Header offset, ' . ($vc === 'm' ? 'mobile' : 'desktop'), $offset === null ? 'not measured' : $offset . ' px');
        }
        foreach ($p->fonts() as $f) {
            $rows .= self::row('Font ' . $f['family'] . ' ' . $f['weight'] . ' ' . $f['style'], sprintf('size %.1f%%, ascent %.1f%%, descent %.1f%%', $f['size'], $f['ascent'], $f['descent']));
        }
        $pages = $p->pages();
        $list = '';
        foreach (array_slice($pages, 0, self::SHOWN_PAGES, true) as $path => $entries) {
            $cell = static fn(?array $e): string => $e === null ? '—' : ($e['lcp'] === '' ? 'not an image' : $e['lcp']);
            $list .= '<tr><td>' . self::e((string) $path) . '</td><td>' . self::e($cell($entries['m'] ?? null)) . '</td><td>'
                . self::e($cell($entries['d'] ?? null)) . '</td><td>' . self::e(gmdate('Y-m-d', max([0, ...array_column($entries, 't')]))) . '</td></tr>';
        }
        $action = self::e(Uri::base() . 'index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw');

        return '<table class="table" data-edgeperf-learned><tbody>' . $rows . '</tbody></table>'
            . '<h4>' . self::e(sprintf('Pages (%d)', count($pages))) . '</h4>'
            . ($list === '' ? '' : '<table class="table table-sm"><thead><tr><th scope="col">Path</th><th scope="col">LCP image, mobile</th><th scope="col">LCP image, desktop</th><th scope="col">Measured</th></tr></thead><tbody>' . $list . '</tbody></table>')
            . '<button type="submit" class="btn btn-danger btn-sm" formaction="' . $action . '" formmethod="post" formnovalidate name="edgeperf_action" value="reset"'
            . ' onclick="return confirm(\'Clear everything learned? Pages fall back to safe defaults until measured again.\')">Reset learned data</button>';
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><td>' . self::e($label) . '</td><td>' . self::e($value) . '</td></tr>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
