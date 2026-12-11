<?php

declare(strict_types=1);

namespace EdgePerf\Wordpress;

/**
 * Deletes published stylesheets nobody uses any more. Pages in a page cache may still link an old copy,
 * so a file goes only after it has not been served for RETAIN seconds (the publisher refreshes the mtime
 * of the copy in use at most once a day).
 */
final class Housekeeping
{
    public const HOOK = 'edgeperf_cleanup';

    public const RETAIN = 30 * 86400;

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
        if ($dir === null) {
            return;
        }
        $removed = 0;
        foreach (glob($dir . '/theme-*.css') ?: [] as $file) {
            $mtime = filemtime($file);
            if ($mtime === false || time() - $mtime <= self::RETAIN) {
                continue;
            }
            // $file comes from glob() on our own directory and file-name pattern, never from a request.
            if (unlink($file)) { // nosemgrep
                $removed++;
            }
        }
        if ($removed > 0) {
            Log::event('fonts.cleaned', ['removed' => $removed]);
        }
    }

    /** uploads/edgeperf, or null when uploads are unavailable. */
    public static function dir(): ?string
    {
        $uploads = wp_upload_dir(null, false);

        return $uploads['error'] !== false ? null : $uploads['basedir'] . '/edgeperf';
    }
}
