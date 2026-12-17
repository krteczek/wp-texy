<?php

declare(strict_types=1);

namespace WpTexy\Compat;

defined('ABSPATH') || exit;

/**
 * Kontrola prostředí před spuštěním pluginu.
 *
 * Soubor musí zůstat kompatibilní s PHP 7.4, protože se načítá
 * ještě před kontrolou požadované verze PHP.
 *
 * Hlášky se překládají až při vykreslení notice (hook admin_notices),
 * protože dřívější volání __() spouští varování o brzkém načtení překladů.
 */
final class Requirements
{
    public const MIN_PHP = '8.4';

    /** Nejnižší podporovaná verze WordPressu. Starší se nepodporují a netestují. */
    public const MIN_WP = '7.0';

    /** Jediná podporovaná hlavní verze WordPressu. Starší ani novější řady nejsou podporované. */
    public const SUPPORTED_WP_MAJOR = '7';

    /**
     * Třída, podle které poznáme, že je knihovna Texy dostupná.
     * Při prefixaci knihovny (Strauss) se změní zde a jinde se neupravuje nic.
     */
    public const TEXY_CLASS = 'Texy\\Texy';

    public const PROBLEM_PHP    = 'php';
    public const PROBLEM_WP     = 'wp';
    public const PROBLEM_VENDOR = 'vendor';
    public const PROBLEM_TEXY   = 'texy';

    /**
     * Ověří prostředí a pokud je v pořádku, načte vendor/autoload.php.
     *
     * @param string $pluginDir Adresář pluginu včetně koncového lomítka.
     * @return string|null Kód prvního nalezeného problému, nebo null.
     */
    public static function check(string $pluginDir): ?string
    {
        if (version_compare(PHP_VERSION, self::MIN_PHP, '<')) {
            return self::PROBLEM_PHP;
        }

        // Podporovaná je pouze řada 7.x. Neznámá verze i jiná hlavní verze
        // se berou jako nepodporované (fail closed).
        $wpVersion = self::wordPressVersion();

        if (
            version_compare($wpVersion, self::MIN_WP, '<')
            || explode('.', $wpVersion, 2)[0] !== self::SUPPORTED_WP_MAJOR
        ) {
            return self::PROBLEM_WP;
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
     * Číselná část verze WordPressu. Předvydání (7.1-beta2, 7.1-RC1) se
     * porovnávají podle čísla, ne podle přípony.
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
     * Zobrazí v administraci chybovou hlášku
     * jen uživatelům, kteří mohou spravovat pluginy.
     */
    public static function report(string $problem): void
    {
        $notice = static function () use ($problem): void {
            if (!current_user_can('activate_plugins')) {
                return;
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

            case self::PROBLEM_VENDOR:
                return __('The vendor directory is missing. Run "composer install --no-dev" in the plugin directory or reinstall the plugin.', 'wp-texy');

            case self::PROBLEM_TEXY:
                return __('The Texy library was not found. Run "composer install --no-dev" in the plugin directory or reinstall the plugin.', 'wp-texy');

            default:
                return __('The plugin cannot start.', 'wp-texy');
        }
    }
}
