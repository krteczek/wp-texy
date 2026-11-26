<?php

declare(strict_types=1);

namespace WpTexy;

defined('ABSPATH') || exit;

/**
 * Vstupní bod pluginu WP Texy!.
 *
 * Spouští se z wp-texy.php až po úspěšné kontrole prostředí
 * (viz Compat\Requirements). Zatím jen registruje překlady
 * a oznamuje ostatním pluginům, že je WP Texy! připravena.
 * Engine, profily a filtry obsahu přibudou v dalších krocích.
 */
final class Plugin
{
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        $plugin = new self();

        add_action('init', [$plugin, 'loadTextdomain']);
        add_action('plugins_loaded', [$plugin, 'announce']);
    }

    public function loadTextdomain(): void
    {
        load_plugin_textdomain(
            'wp-texy',
            false,
            dirname(plugin_basename(WP_TEXY_FILE)) . '/languages'
        );
    }

    /**
     * Oznámí, že je WP Texy! načtena.
     * Jiné pluginy (např. Texyla) se mohou na akci navěsit
     * a ověřit si verzi veřejného API.
     */
    public function announce(): void
    {
        /**
         * WP Texy! je načtena a její veřejné API je dostupné.
         *
         * @param int $apiVersion Verze veřejného API.
         */
        do_action('wp-texy/loaded', WP_TEXY_API_VERSION);
    }
}
