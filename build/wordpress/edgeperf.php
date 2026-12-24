<?php
/**
 * Plugin Name: Yoolab Edge Performance for YOOtheme Pro
 * Description: Deferred UIkit without layout shift, and LCP-aware image loading learned from real visits, for YOOtheme Pro.
 * Version: {{VERSION}}
 * Author: Lucas C.S.
 * Author URI: https://github.com/lucascouts
 * License: MIT
 * Text Domain: edgeperf
 * Requires at least: 6.4
 * Requires PHP: 8.3
 */

defined('ABSPATH') || exit();

// Scheduled events are re-created on the next load; uninstall.php removes the stored data.
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('edgeperf_cleanup');
    wp_clear_scheduled_hook('edgeperf_purge_all');
    wp_clear_scheduled_hook('edgeperf_purge_pending');
    delete_option('edgeperf_purge_pending'); // its wp-cron run is gone too
});

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', function () {
    // YOOtheme Pro is not the active theme: stay inert.
    if (!class_exists(\YOOtheme\Application::class, false)) {
        return;
    }

    require __DIR__ . '/vendor/autoload.php';
    require __DIR__ . '/modules/edgeperf-wordpress/bootstrap.php';
}, 20);
