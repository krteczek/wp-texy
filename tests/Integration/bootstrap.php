<?php

declare(strict_types=1);

/**
 * Bootstrap integračních testů.
 *
 * Spouští se proti reálnému WordPressu přes proměnnou WP_LOAD_PATH:
 *
 *   $env:WP_LOAD_PATH = 'C:\laragon\www\wordpress\wp-load.php'
 *   php vendor/phpunit/phpunit/phpunit -c phpunit-integration.xml
 */

$wpLoad = getenv('WP_LOAD_PATH');

if (!is_string($wpLoad) || $wpLoad === '' || !is_file($wpLoad)) {
    define('WP_TEXY_INTEGRATION_AVAILABLE', false);

    return;
}

if (!defined('WP_USE_THEMES')) {
    define('WP_USE_THEMES', false);
}

require_once $wpLoad;

if (!function_exists('wp_texy_policy')) {
    require_once dirname(__DIR__, 2) . '/texy.php';
}

define('WP_TEXY_INTEGRATION_AVAILABLE', true);
