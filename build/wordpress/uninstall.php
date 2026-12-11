<?php
/**
 * Removes everything the plugin stored: learned profile, settings, scheduled events and the published
 * stylesheets in uploads/edgeperf. Runs without the plugin loaded, so it uses WordPress functions only.
 */

defined('WP_UNINSTALL_PLUGIN') || exit();

delete_option('edgeperf_profile');
delete_option('edgeperf_settings');
delete_option('edgeperf_purge_pending');
delete_transient('edgeperf_purged_at');
wp_clear_scheduled_hook('edgeperf_cleanup');
wp_clear_scheduled_hook('edgeperf_purge_all');
wp_clear_scheduled_hook('edgeperf_purge_pending');

$edgeperf_uploads = wp_upload_dir(null, false);
if ($edgeperf_uploads['error'] === false) {
    $edgeperf_dir = $edgeperf_uploads['basedir'] . '/edgeperf';
    // Only our own file names; the directory is removed when nothing else is in it.
    foreach (glob($edgeperf_dir . '/theme-*.css') ?: [] as $edgeperf_file) {
        unlink($edgeperf_file); // nosemgrep
    }
    if (is_dir($edgeperf_dir)) {
        @rmdir($edgeperf_dir);
    }
}
