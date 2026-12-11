<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

use EdgePerf\Stylesheets;

/** Daily wp-cron run of Stylesheets::cleanup() on uploads/edgeperf. */
final class Housekeeping
{
    public const HOOK = 'edgeperf_cleanup';

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'cleanup']);
        add_action('init', static function (): void {
            if (wp_next_scheduled(self::HOOK) === false) {
                wp_schedule_event(time() + 3600, 'daily', self::HOOK);
            }
        });
    }

    public function cleanup(): void
    {
        $dir = self::dir();
        if ($dir !== null) {
            Stylesheets::cleanup($dir, time());
        }
    }

    /** uploads/edgeperf, or null when uploads are unavailable. */
    public static function dir(): ?string
    {
        $uploads = wp_upload_dir(null, false);

        return $uploads['error'] !== false ? null : $uploads['basedir'] . '/edgeperf';
    }
}
