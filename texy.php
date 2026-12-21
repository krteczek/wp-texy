<?php
/**
 * Plugin Name:       WP Texy!
 * Description:       Text-to-HTML processing with Texy! for WordPress: engine, profiles, safe mode and public API for editor integrations.
 * Version:           0.1.0
 * Requires at least: 7.0
 * Requires PHP:      8.4
 * Author:            Petr Vaněk
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-texy
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

define('WP_TEXY_VERSION', '0.1.0');

/**
 * Verze veřejného API.
 * Jiné pluginy si podle ní ověřují kompatibilitu.
 */
define('WP_TEXY_API_VERSION', 1);

define('WP_TEXY_FILE', __FILE__);
define('WP_TEXY_DIR', plugin_dir_path(__FILE__));

// Requirements.php musí zůstat kompatibilní s PHP 7.4,
// protože se načítá ještě před kontrolou požadované verze PHP.
require_once WP_TEXY_DIR . 'src/Compat/Requirements.php';

(static function (): void {
    $problem = \WpTexy\Compat\Requirements::check(WP_TEXY_DIR);

    if ($problem !== null) {
        // Plugin nenabootuje, ale uložený Texy zdroj se nesmí vypsat
        // jako surové HTML: zůstane aspoň nouzový sanitizér.
        \WpTexy\Compat\Requirements::registerEmergencySanitizer();
        \WpTexy\Compat\Requirements::report($problem);
        return;
    }

    \WpTexy\Plugin::boot();
})();
