<?php

declare(strict_types=1);

namespace EdgePerf;

/**
 * Files behind FontFallback: reading the theme stylesheet from disk and publishing the rewritten copy
 * as <dir>/theme-<hash>.css. Content-addressed: a changed profile or theme style gives a new file, so
 * page caches and browsers never see a stale mix. Copies in use get their mtime refreshed once a day;
 * cleanup() deletes copies unused for RETAIN seconds (cached pages may still link an old one).
 */
final class Stylesheets
{
    public const RETAIN = 30 * 86400;

    /**
     * Hard cap on published copies. At the cap nothing new is written and the page keeps the original
     * theme stylesheet (no fallback fonts): deleting a copy instead could break cached pages linking it.
     */
    public const MAX_COPIES = 100; // ~60 MB worst case at ~600 KB per copy

    /**
     * Reads a stylesheet by URL path, only inside $root and only *.css.
     *
     * @param string $urlBase URL path that $root is served from ('' = the domain root); other URLs are not read
     */
    public static function reader(string $root, string $urlBase = ''): \Closure
    {
        $prefix = rtrim($urlBase, '/') . '/';

        return static function (string $urlPath) use ($root, $prefix): ?string {
            if (!str_starts_with($urlPath, $prefix)) {
                return null;
            }
            $urlPath = substr($urlPath, strlen($prefix));
            $base = realpath($root);
            $file = realpath(rtrim($root, '/') . '/' . ltrim($urlPath, '/'));
            if ($base === false || $file === false || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !str_ends_with($file, '.css')) {
                return null;
            }
            $css = file_get_contents($file);

            return $css === false ? null : $css;
        };
    }

    /** @param string $dir absolute directory, $baseUrl its public URL (no trailing slash) */
    public static function publisher(string $dir, string $baseUrl): \Closure
    {
        return static function (string $hash, string $css) use ($dir, $baseUrl): ?string {
            if (!preg_match('/^[0-9a-f]{16}$/', $hash)) {
                return null;
            }
            $file = $dir . '/theme-' . $hash . '.css';
            if (!is_file($file)) {
                if (count(glob($dir . '/theme-*.css') ?: []) >= self::MAX_COPIES) {
                    Log::event('fonts.cap_reached', ['max' => self::MAX_COPIES]);

                    return null;
                }
                if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
                    return null;
                }
                $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
                if (file_put_contents($tmp, $css) === false || !rename($tmp, $file)) {
                    // Temp name is built above from a hash and random bytes, never from request input.
                    @unlink($tmp); // nosemgrep
                    Log::event('fonts.publish_failed', []);

                    return null;
                }
                Log::event('fonts.published', ['file' => basename($file)]);
            } elseif (time() - (int) filemtime($file) > 86400) {
                touch($file); // still in use: keeps cleanup() from deleting it
            }

            return $baseUrl . '/theme-' . $hash . '.css';
        };
    }

    /** Deletes published copies unused for RETAIN seconds; returns how many. */
    public static function cleanup(string $dir, int $now): int
    {
        $removed = 0;
        foreach (glob($dir . '/theme-*.css') ?: [] as $file) {
            $mtime = filemtime($file);
            if ($mtime === false || $now - $mtime <= self::RETAIN) {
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

        return $removed;
    }
}
