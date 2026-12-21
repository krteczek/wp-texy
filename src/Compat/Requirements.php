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
     * Nouzová ochrana uloženého Texy obsahu, když plugin nemůže nabootovat.
     *
     * Texy zdroj se ukládá s obejitým KSES, takže bez pluginu by ho
     * WordPress vypsal jako surové HTML (stored XSS). Dokud je plugin
     * aktivní, i při nesplněných požadavcích proto registrujeme minimální
     * sanitizér: obsah příspěvků s příznakem `_wp_texy = 1` projde
     * standardním post KSES, excerpt stejně. Jsou-li v nastavení
     * zapnuté Texy komentáře nebo popisy termínů, escapuje se i jejich
     * HTML (v normálním režimu je guest profil escapuje také; bez
     * pluginu by komentář uživatele s `unfiltered_html` prošel jako
     * surové HTML). Zbytek pluginu se nenačítá.
     *
     * Deaktivaci pluginu tím ošetřit nelze; ta je zdokumentovaná
     * jako bezpečnostní riziko v readme.
     */
    public static function registerEmergencySanitizer(): void
    {
        add_filter('the_content', array(__CLASS__, 'emergencyContent'), 5);
        add_filter('the_content_feed', array(__CLASS__, 'emergencyContent'), 5);
        add_filter('get_the_excerpt', array(__CLASS__, 'emergencyExcerpt'), 9, 2);
        add_filter('the_excerpt_rss', array(__CLASS__, 'emergencyExcerpt'), 9);
        // Stejné priority jako v normálním režimu: před make_clickable
        // a wpautop, které by jinak pracovaly nad surovým zdrojem.
        add_filter('comment_text', array(__CLASS__, 'emergencyComment'), 8);
        add_filter('term_description', array(__CLASS__, 'emergencyTermDescription'), 9);
    }

    /**
     * Sanitizuje obsah aktuálního příspěvku, je-li označený jako Texy.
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
     * Sanitizuje excerpt příspěvku označeného jako Texy.
     *
     * @param string $excerpt
     * @param mixed  $post Příspěvek z filtru get_the_excerpt, jinak aktuální.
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
     * Escapuje HTML komentáře, jsou-li Texy komentáře zapnuté.
     *
     * @param string $commentText
     * @return string
     */
    public static function emergencyComment($commentText)
    {
        return self::emergencyGuestContent($commentText, 'comments');
    }

    /**
     * Escapuje HTML popisu termínu, jsou-li Texy popisy zapnuté.
     *
     * @param string $description
     * @return string
     */
    public static function emergencyTermDescription($description)
    {
        return self::emergencyGuestContent($description, 'terms');
    }

    /**
     * Guest obsah (komentáře, termíny) se v normálním režimu renderuje
     * guest profilem, který surové HTML escapuje. Nouzově proto stačí
     * escapovat; Texy syntaxe se ukáže jako zdroj. Bez zapnutého
     * nastavení se obsah nechává být — pak platí běžné chování
     * WordPressu, ne Texy.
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
     * Čte nastavení přímo z option; Settings třída nemusí být načtená.
     * Uložené hodnoty prošly sanitizací na bool, ručně zapsané tvary
     * se berou stejně jako v Settings::toBool().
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

        // Heslem chráněný příspěvek posílá do filtru formulář od WordPressu,
        // ne uložený zdroj; ten se sanitizovat nesmí.
        if (function_exists('post_password_required') && post_password_required($post)) {
            return $content;
        }

        if (function_exists('wp_kses_post')) {
            return wp_kses_post($content);
        }

        return htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
