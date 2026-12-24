<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\EdgePerf\Extension;

defined('_JEXEC') or exit;

use EdgePerf\BeaconEndpoint;
use EdgePerf\Joomla\PageCache;
use EdgePerf\Joomla\Site;
use EdgePerf\Joomla\Store;
use EdgePerf\Log;
use EdgePerf\Settings;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\EventInterface;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use YOOtheme\Application;

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
final class EdgePerf extends CMSPlugin implements SubscriberInterface
{
    private ?Site $site = null;

    private ?PageCache $cache = null;

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => ['onAfterInitialise', Priority::LOW],
            // Runs late so other plugins' changes are in the body; Joomla's page cache stores the
            // body later, in onAfterRespond, so cached pages are the optimised ones.
            'onAfterRender' => ['onAfterRender', Priority::LOW],
            'onAjaxEdgeperf' => 'onAjax',
            'onExtensionAfterSave' => 'onExtensionAfterSave',
        ];
    }

    public function onAfterInitialise(): void
    {
        // Always autoloadable: the options field needs our classes even when YOOtheme is not booted.
        require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
    }

    public function onAfterRender(): void
    {
        $app = $this->getApplication();
        $input = $app->getInput();
        if (!$app->isClient('site') || !class_exists(Application::class, false)
            || $input->getMethod() !== 'GET' || $input->getCmd('option') === 'com_ajax'
            || $app->getDocument()?->getType() !== 'html') {
            return;
        }
        $path = Uri::getInstance()->getPath();
        $app->setBody($this->site()->render(
            $app->getBody(),
            $path === '' ? '/' : $path,
            $this->settings(),
            Uri::root() . 'index.php?option=com_ajax&group=system&plugin=edgeperf&format=raw',
        ));
    }

    /** Site: the beacon (public, validated, budgeted). Administrator: the options field's reset button. */
    public function onAjax(EventInterface $event): void
    {
        $app = $this->getApplication();
        if ($app->isClient('administrator')) {
            $user = $app->getIdentity();
            if ($user === null || !$user->authorise('core.admin') || !Session::checkToken('post')) {
                throw new \RuntimeException('Not allowed.', 403);
            }
            if ($app->getInput()->post->getCmd('edgeperf_action') === 'reset') {
                $this->site()->reset();
                $app->enqueueMessage('Learned data cleared; pages will be measured again.', 'message');
            }
            $app->redirect(Uri::base() . 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $this->extensionId());
        }
        if ($app->getInput()->getMethod() !== 'POST') {
            $app->setHeader('status', '405', true);

            return;
        }
        $body = (string) file_get_contents('php://input', false, null, 0, BeaconEndpoint::MAX_BODY + 1);
        $app->setHeader('status', (string) $this->site()->beacon($body), true);
    }

    /** Saving this plugin's options changes every page: clear the page cache. */
    public function onExtensionAfterSave(EventInterface $event): void
    {
        $args = $event->getArguments();
        $context = $args['context'] ?? $args[0] ?? '';
        $table = $args['subject'] ?? $args[1] ?? null;
        if ($context !== 'com_plugins.plugin' || !is_object($table) || ($table->element ?? '') !== 'edgeperf') {
            return;
        }
        Log::event('settings.saved', []);
        $this->cache()->purgeAll(true);
    }

    private function settings(): Settings
    {
        $values = [];
        foreach (['defer' => 1, 'lcp' => 1, 'beacon' => 1, 'font_fallback' => 1, 'font_preload' => 0, 'hold_paint' => 0] as $key => $default) {
            $values[$key] = (int) $this->params->get($key, $default) === 1;
        }

        return Settings::fromArray($values);
    }

    private function site(): Site
    {
        return $this->site ??= new Site($this->store(), $this->cache());
    }

    private function cache(): PageCache
    {
        return $this->cache ??= new PageCache(
            $this->store(),
            Factory::getContainer()->get(CacheControllerFactoryInterface::class),
            PluginHelper::isEnabled('system', 'cache'),
        );
    }

    private function store(): Store
    {
        return new Store(Factory::getContainer()->get(DatabaseInterface::class));
    }

    private function extensionId(): int
    {
        $plugin = PluginHelper::getPlugin('system', 'edgeperf');

        return is_object($plugin) ? (int) ($plugin->id ?? 0) : 0;
    }
}
