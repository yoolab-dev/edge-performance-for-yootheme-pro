<?php
/**
 * Joomla wiring for the YT Perf experiment. YOOtheme's system plugin requires every
 * templates/<name>/template_bootstrap.php on onAfterInitialise, so copying this file and
 * yt-perf-experiment.php into templates/ytperf/ activates the experiment without installing an
 * extension. Glob order puts templates/yootheme first, so YOOtheme's classes are loaded already.
 * Inactive unless the request carries ?ytperf=<modules>. LAB copies only.
 */

declare(strict_types=1);

use Joomla\CMS\Factory;

require_once __DIR__ . '/yt-perf-experiment.php';

(static function (): void {
    $app = Factory::getApplication();
    if (!\YtPerfExperiment\modules() || !$app->isClient('site') || !class_exists(\YOOtheme\Event::class)) {
        return;
    }
    \YtPerfExperiment\register_metadata_listener();

    $app->getDispatcher()->addListener('onAfterRender', static function () use ($app): void {
        $html = (string) $app->getBody();
        $head = \YtPerfExperiment\head_css();
        if ($head !== '') {
            $html = preg_replace('/<\/head>/i', $head . '</head>', $html, 1);
        }
        $app->setBody(\YtPerfExperiment\transform_html($html));
    });
})();
