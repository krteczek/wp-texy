<?php

declare(strict_types=1);

/**
 * Cleanup when the plugin is deleted through the admin.
 *
 * Post and comment content is not deleted: the Texy source stays in
 * post_content_filtered and post_content holds safe fallback HTML, so
 * the site keeps printing readable content without the plugin. The
 * `_wp_texy` flag and the policy snapshot stay too, so a later
 * reinstall finds the source and its policy intact. Only derived
 * data — options and the rendered-HTML cache — is removed.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Cleans up the derived data of a single site.
 */
$cleanup = static function (): void {
    // Options
    delete_option('wp_texy_settings');
    delete_option('wp_texy_cache_epoch');
    delete_option('wp_texy_version');
    delete_option('wp_texy_source_hashes');

    // Rendered HTML cache only. `_wp_texy`, `_wp_texy_policy` and
    // `_wp_texy_policy_hash` stay on purpose (see the file header).
    // wp_texy_source_hashes is deleted above as a leftover of the old
    // foreign-content guard.
    delete_post_meta_by_key('_wp_texy_html');
    delete_post_meta_by_key('_wp_texy_html_fingerprint');
};

if (is_multisite()) {
    // Deleting the plugin removes its files for the whole network, and by
    // uninstall time it is already deactivated everywhere, so a network
    // activation check can never pass here. Clean every site; sites that
    // never used the plugin simply have nothing to delete.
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
