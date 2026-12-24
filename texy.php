<?php
/**
 * Plugin Name:       WP Texy!
 * Description:       Text-to-HTML processing with Texy! for WordPress: engine, profiles, safe mode and public API for editor integrations.
 * Version:           0.2.0
 * Requires at least: 7.0
 * Requires PHP:      8.4
 * Author:            Petr Vaněk
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-texy
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

define('WP_TEXY_VERSION', '0.2.0');

/**
 * Public API version.
 * Other plugins use it to check compatibility.
 */
define('WP_TEXY_API_VERSION', 1);

define('WP_TEXY_FILE', __FILE__);
define('WP_TEXY_DIR', plugin_dir_path(__FILE__));

// Requirements.php must stay compatible with PHP 7.4,
// because it is loaded before the required PHP version is checked.
require_once WP_TEXY_DIR . 'src/Compat/Requirements.php';

(static function (): void {
    $problem = \WpTexy\Compat\Requirements::check(WP_TEXY_DIR);

    if ($problem !== null) {
        // The plugin will not boot, but stored Texy source must not be output
        // as raw HTML: at least the emergency sanitizer remains.
        \WpTexy\Compat\Requirements::registerEmergencySanitizer();
        \WpTexy\Compat\Requirements::report($problem);
        return;
    }

    \WpTexy\Plugin::boot();
})();
