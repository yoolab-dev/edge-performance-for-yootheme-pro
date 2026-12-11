<?php
/**
 * Plugin Name: Edge Performance for YOOtheme Pro
 * Description: Deferred UIkit without layout shift, and LCP-aware image loading learned from real visits, for YOOtheme Pro.
 * Version: {{VERSION}}
 * License: GPL-2.0-or-later
 * Text Domain: edgeperf
 * Requires at least: 6.4
 * Requires PHP: 8.1
 */

defined('ABSPATH') || exit();

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', function () {
    // YOOtheme Pro is not the active theme: stay inert.
    if (!class_exists(\YOOtheme\Application::class, false)) {
        return;
    }

    require __DIR__ . '/vendor/autoload.php';
    require __DIR__ . '/modules/edgeperf-wordpress/bootstrap.php';
}, 20);
