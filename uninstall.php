<?php

declare(strict_types=1);

/**
 * Úklid při smazání pluginu přes administraci.
 * Obsah příspěvků a komentářů se nemaže (je uložen jako zdrojový Texy text).
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

// Options
delete_option('wp_texy_settings');
delete_option('wp_texy_cache_epoch');
delete_option('wp_texy_version');

// Post meta
delete_post_meta_by_key('_wp_texy');
delete_post_meta_by_key('_wp_texy_policy');
delete_post_meta_by_key('_wp_texy_html');
delete_post_meta_by_key('_wp_texy_html_fingerprint');