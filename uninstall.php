<?php

declare(strict_types=1);

/**
 * Cleanup when the plugin is deleted through the admin.
 * Post and comment content is not deleted (it is stored as Texy source text).
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Cleans up the data of a single site.
 */
$cleanup = static function (): void {
    // Options
    delete_option('wp_texy_settings');
    delete_option('wp_texy_cache_epoch');
    delete_option('wp_texy_version');

    // Post meta
    delete_post_meta_by_key('_wp_texy');
    delete_post_meta_by_key('_wp_texy_policy');
    delete_post_meta_by_key('_wp_texy_policy_hash');
    delete_post_meta_by_key('_wp_texy_html');
    delete_post_meta_by_key('_wp_texy_html_fingerprint');
};

$networkActive = false;

if (is_multisite() && function_exists('is_plugin_active_for_network')) {
    $plugin = defined('WP_UNINSTALL_PLUGIN') ? (string) WP_UNINSTALL_PLUGIN : '';
    $networkActive = $plugin !== '' && is_plugin_active_for_network(plugin_basename($plugin));
}

if (is_multisite() && $networkActive) {
    // Network activation: data must disappear from every site in the network.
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
    // A regular uninstall handles only the current site, even on multisite.
    $cleanup();
}
