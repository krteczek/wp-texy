<?php

declare(strict_types=1);

namespace WpTexy\Compat;

defined('ABSPATH') || exit;

/**
 * Environment check before the plugin starts.
 *
 * The file must stay compatible with PHP 7.4 because it is loaded
 * before the required PHP version is checked.
 *
 * Messages are translated only when the notice is rendered (the
 * admin_notices hook), because calling __() earlier triggers a warning
 * about translations being loaded too early.
 */
final class Requirements
{
    public const MIN_PHP = '8.4';

    /** Lowest supported WordPress version. Older ones are neither supported nor tested. */
    public const MIN_WP = '7.0';

    /** The only supported WordPress major version. Older and newer series are not supported. */
    public const SUPPORTED_WP_MAJOR = '7';

    /**
     * The class by which we tell that the Texy library is available.
     * When the library is prefixed (Strauss) it changes here and nowhere else.
     */
    public const TEXY_CLASS = 'Texy\\Texy';

    public const PROBLEM_PHP    = 'php';
    public const PROBLEM_MBSTRING = 'mbstring';
    public const PROBLEM_WP     = 'wp';
    public const PROBLEM_VENDOR = 'vendor';
    public const PROBLEM_TEXY   = 'texy';

    /**
     * Checks the environment and, if it is fine, loads vendor/autoload.php.
     *
     * @param string $pluginDir Plugin directory including the trailing slash.
     * @param callable|null $extensionLoaded Test seam; defaults to extension_loaded().
     * @return string|null Code of the first problem found, or null.
     */
    public static function check(string $pluginDir, $extensionLoaded = null): ?string
    {
        if (version_compare(PHP_VERSION, self::MIN_PHP, '<')) {
            return self::PROBLEM_PHP;
        }

        // Only the 7.x series is supported. An unknown version or a
        // different major version counts as unsupported (fail closed).
        $wpVersion = self::wordPressVersion();

        if (
            version_compare($wpVersion, self::MIN_WP, '<')
            || explode('.', $wpVersion, 2)[0] !== self::SUPPORTED_WP_MAJOR
        ) {
            return self::PROBLEM_WP;
        }

        // Texy requires ext-mbstring; the release ZIP bundles vendor/, so
        // Composer never checks it on the target server.
        $loaded = $extensionLoaded !== null ? $extensionLoaded : 'extension_loaded';

        if (!$loaded('mbstring')) {
            return self::PROBLEM_MBSTRING;
        }

        $autoload = $pluginDir . 'vendor/autoload.php';

        if (!is_file($autoload)) {
            return self::PROBLEM_VENDOR;
        }

        require_once $autoload;

        if (!class_exists(self::TEXY_CLASS)) {
            return self::PROBLEM_TEXY;
        }

        return null;
    }

    /**
     * The numeric part of the WordPress version. Pre-releases (7.1-beta2,
     * 7.1-RC1) are compared by number, not by suffix.
     */
    public static function wordPressVersion(): string
    {
        $version = isset($GLOBALS['wp_version']) && is_string($GLOBALS['wp_version'])
            ? $GLOBALS['wp_version']
            : '';

        $parts = explode('-', $version, 2);

        return $parts[0];
    }

    /**
     * Emergency protection of stored Texy content when the plugin cannot boot.
     *
     * Migrated posts are safe without the plugin (source in
     * post_content_filtered, safe HTML in post_content), but a legacy
     * post may still carry the KSES-bypassing source in post_content,
     * and the explicit excerpt is still a Texy source. While the plugin
     * is active, even when the requirements are not met we therefore
     * register a minimal sanitizer: the content of posts flagged
     * `_wp_texy = 1` goes through the standard post KSES, and so does the
     * excerpt. If Texy comments or term descriptions are enabled in the
     * settings, their HTML is escaped too (in normal operation the guest
     * profile escapes it as well; without the plugin, a comment by a user
     * with `unfiltered_html` would pass through as raw HTML). The rest of
     * the plugin is not loaded.
     */
    public static function registerEmergencySanitizer(): void
    {
        add_filter('the_content', array(__CLASS__, 'emergencyContent'), 5);
        add_filter('the_content_feed', array(__CLASS__, 'emergencyContent'), 5);
        add_filter('get_the_excerpt', array(__CLASS__, 'emergencyExcerpt'), 9, 2);
        add_filter('the_excerpt_rss', array(__CLASS__, 'emergencyExcerpt'), 9);
        // The same priorities as in normal operation: before make_clickable
        // and wpautop, which would otherwise work on the raw source.
        add_filter('comment_text', array(__CLASS__, 'emergencyComment'), 8);
        add_filter('term_description', array(__CLASS__, 'emergencyTermDescription'), 9);
    }

    /**
     * Sanitizes the current post's content if it is flagged as Texy.
     *
     * @param string $content
     * @return string
     */
    public static function emergencyContent($content)
    {
        $post = function_exists('get_post') ? get_post() : null;

        return self::emergencySanitize($content, $post);
    }

    /**
     * Sanitizes the excerpt of a post flagged as Texy.
     *
     * @param string $excerpt
     * @param mixed  $post Post from the get_the_excerpt filter, otherwise the current one.
     * @return string
     */
    public static function emergencyExcerpt($excerpt, $post = null)
    {
        if (!is_object($post) && function_exists('get_post')) {
            $post = get_post($post);
        }

        return self::emergencySanitize($excerpt, $post);
    }

    /**
     * Escapes comment HTML if Texy comments are enabled.
     *
     * @param string $commentText
     * @return string
     */
    public static function emergencyComment($commentText)
    {
        return self::emergencyGuestContent($commentText, 'comments');
    }

    /**
     * Escapes term description HTML if Texy descriptions are enabled.
     *
     * @param string $description
     * @return string
     */
    public static function emergencyTermDescription($description)
    {
        return self::emergencyGuestContent($description, 'terms');
    }

    /**
     * Guest content (comments, terms) is rendered in normal operation
     * with the guest profile, which escapes raw HTML. In an emergency,
     * escaping is therefore enough; the Texy syntax shows as source.
     * Without the setting enabled the content is left alone — then the
     * usual WordPress behavior applies, not Texy.
     *
     * @param mixed $content
     * @param string $setting
     * @return string
     */
    private static function emergencyGuestContent($content, $setting)
    {
        if (!is_string($content) || $content === '' || !self::settingEnabled($setting)) {
            return is_string($content) ? $content : '';
        }

        return htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Reads the settings directly from the option; the Settings class
     * may not be loaded. Stored values were sanitized to bool; manually
     * written forms are treated the same as in Settings::toBool().
     *
     * @param string $key
     * @return bool
     */
    private static function settingEnabled($key)
    {
        if (!function_exists('get_option')) {
            return false;
        }

        $settings = get_option('wp_texy_settings', array());

        if (!is_array($settings) || !array_key_exists($key, $settings)) {
            return false;
        }

        $value = $settings[$key];

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), array('', '0', 'false', 'no', 'off'), true);
        }

        return false;
    }

    /**
     * @param mixed $content
     * @param mixed $post
     * @return string
     */
    private static function emergencySanitize($content, $post)
    {
        if (!is_string($content) || $content === '' || !is_object($post) || !isset($post->ID)) {
            return is_string($content) ? $content : '';
        }

        if (!function_exists('get_post_meta') || (int) get_post_meta((int) $post->ID, '_wp_texy', true) !== 1) {
            return $content;
        }

        // A password-protected post sends the WordPress form into the
        // filter, not the stored source; that must not be sanitized.
        if (function_exists('post_password_required') && post_password_required($post)) {
            return $content;
        }

        if (function_exists('wp_kses_post')) {
            return wp_kses_post($content);
        }

        return htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Shows an error notice in the admin
     * only to users who can manage plugins.
     */
    public static function report(string $problem): void
    {
        $notice = static function () use ($problem): void {
            if (!current_user_can('activate_plugins')) {
                return;
            }

            // The plugin did not boot, so Plugin::loadTextdomain() did not load
            // the text domain. For a ZIP install outside WordPress.org we load
            // the bundled translation here; admin_notices runs after init, so
            // this is not loading translations too early.
            if (function_exists('load_plugin_textdomain') && function_exists('plugin_basename')) {
                load_plugin_textdomain(
                    'wp-texy',
                    false,
                    dirname(dirname(dirname(plugin_basename(__FILE__)))) . '/languages'
                );
            }

            printf(
                '<div class="notice notice-error"><p><strong>WP Texy!</strong> %s</p></div>',
                esc_html(self::message($problem))
            );
        };

        add_action('admin_notices', $notice);
        add_action('network_admin_notices', $notice);
    }

    private static function message(string $problem): string
    {
        switch ($problem) {
            case self::PROBLEM_PHP:
                return sprintf(
                    /* translators: 1: required PHP version, 2: PHP version running on this server */
                    __('The plugin requires PHP %1$s or newer. This server runs PHP %2$s.', 'wp-texy'),
                    self::MIN_PHP,
                    PHP_VERSION
                );

            case self::PROBLEM_WP:
                return sprintf(
                    /* translators: 1: minimum WordPress version, 2: supported WordPress major version, 3: WordPress version running on this site */
                    __('The plugin supports WordPress %1$s and newer within the %2$s.x series. This site runs WordPress %3$s.', 'wp-texy'),
                    self::MIN_WP,
                    self::SUPPORTED_WP_MAJOR,
                    self::wordPressVersion()
                );

            case self::PROBLEM_MBSTRING:
                return __('The plugin requires the PHP mbstring extension. Enable ext-mbstring on this server.', 'wp-texy');

            case self::PROBLEM_VENDOR:
                return __('The vendor directory is missing. Run "composer install --no-dev" in the plugin directory or reinstall the plugin.', 'wp-texy');

            case self::PROBLEM_TEXY:
                return __('The Texy library was not found. Run "composer install --no-dev" in the plugin directory or reinstall the plugin.', 'wp-texy');

            default:
                return __('The plugin cannot start.', 'wp-texy');
        }
    }
}
