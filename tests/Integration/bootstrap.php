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
$required = getenv('WP_TEXY_REQUIRE_INTEGRATION') === '1';

if (!is_string($wpLoad) || $wpLoad === '' || !is_file($wpLoad)) {
    if ($required) {
        throw new RuntimeException('WP_LOAD_PATH is missing or does not point to wp-load.php.');
    }

    define('WP_TEXY_INTEGRATION_AVAILABLE', false);

    return;
}

if (!defined('WP_USE_THEMES')) {
    define('WP_USE_THEMES', false);
}

require_once $wpLoad;

if (!function_exists('wp_texy_policy')) {
    // Plugin musí být ve WordPressu aktivovaný. Načítat ho až po wp-load.php
    // by znamenalo, že přijdou o plugins_loaded a init.
    if ($required) {
        throw new RuntimeException('WP Texy! must be active in the WP_LOAD_PATH installation.');
    }

    define('WP_TEXY_INTEGRATION_AVAILABLE', false);

    return;
}

define('WP_TEXY_INTEGRATION_AVAILABLE', true);
