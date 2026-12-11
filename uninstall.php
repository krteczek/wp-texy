<?php

declare(strict_types=1);

/**
 * Úklid při smazání pluginu přes administraci.
 * Obsah příspěvků a komentářů se nemaže (je uložen jako zdrojový Texy text).
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Uklidí data jednoho webu.
 */
$cleanup = static function (): void {
    // Options
    delete_option('wp_texy_settings');
    delete_option('wp_texy_cache_epoch');
    delete_option('wp_texy_version');

    // Post meta
    delete_post_meta_by_key('_wp_texy');
    delete_post_meta_by_key('_wp_texy_policy');
    delete_post_meta_by_key('_wp_texy_html');
    delete_post_meta_by_key('_wp_texy_html_fingerprint');
};

if (is_multisite()) {
    // Při network aktivaci se uninstall.php volá jen jednou, ale data mají
    // zmizet ze všech webů sítě.
    $siteIds = get_sites([
        'fields' => 'ids',
        'number' => 0,
    ]);

    foreach ($siteIds as $siteId) {
        switch_to_blog((int) $siteId);
        $cleanup();
        restore_current_blog();
    }
} else {
    $cleanup();
}
