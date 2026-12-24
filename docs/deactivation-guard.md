# Ochrana po deaktivaci pluginu (návrh mu-pluginu)

Texy zdroj se ukládá v `post_content` s obejitým KSES. Dokud je WP Texy!
aktivní, renderuje ho bezpečně podle politiky autora; když plugin neběží
(deaktivace, smazání souborů), WordPress by zdroj vypsal jako surové HTML —
uložené XSS od přispěvatelů a autorů bez `unfiltered_html`.

Plugin sám to po deaktivaci ohlídat nemůže: deaktivovaný kód se nespustí.
Jediná spolehlivá ochrana je malý **mu-plugin**, který zůstává aktivní
nezávisle na WP Texy!. Nainstalovat ho musí správce webu ručně — plugin
nemá (a nemá mít) právo zapisovat do `wp-content/mu-plugins/`.

## Postup

1. Před deaktivací WP Texy! uložte níže uvedený kód jako
   `wp-content/mu-plugins/wp-texy-guard.php` (adresář případně vytvořte).
2. Teprve potom WP Texy! deaktivujte.
3. Po opětovné aktivaci WP Texy! guard smažte. Guard si sám ověřuje, zda
   je WP Texy! aktivní, a pak nic nedělá, takže zapomenutý soubor
   render nerozbije — přesto do produkce nepatří natrvalo.

Příznak `_wp_texy` a snapshot politiky se při odinstalaci **nemažou**,
takže guard i případná reinstalace poznají, kterých příspěvků se ochrana
týká.

## Šablona

```php
<?php
/**
 * Plugin Name: WP Texy! deactivation guard
 * Description: Sanitizes stored Texy source while WP Texy! is inactive.
 */

declare(strict_types=1);

$wpTexyGuardActive = static function (): bool {
    // Adjust if the plugin directory is not named wp-texy.
    $pluginFile = 'wp-texy/texy.php';
    $active = get_option('active_plugins', []);
    if (is_array($active) && in_array($pluginFile, $active, true)) {
        return true;
    }
    $network = function_exists('get_site_option')
        ? get_site_option('active_sitewide_plugins', [])
        : [];

    return is_array($network) && isset($network[$pluginFile]);
};

$wpTexyGuardSanitize = static function (string $content, mixed $post = null) use ($wpTexyGuardActive): string {
    if ($wpTexyGuardActive()) {
        return $content;
    }
    $post ??= get_post();
    if (!is_object($post) || !isset($post->ID)) {
        return $content;
    }
    if ((int) get_post_meta((int) $post->ID, '_wp_texy', true) !== 1) {
        return $content;
    }
    if (post_password_required($post)) {
        return $content;
    }

    return wp_kses_post($content);
};

add_filter('the_content', static fn (string $c): string => $wpTexyGuardSanitize($c), 5);
add_filter('the_content_feed', static fn (string $c): string => $wpTexyGuardSanitize($c), 5);
add_filter(
    'get_the_excerpt',
    static fn (string $e, mixed $p = null): string => $wpTexyGuardSanitize($e, is_object($p) ? $p : null),
    9,
    2,
);
```

Komentáře a popisy termínů guard neřeší: bez pluginu pro ně platí běžné
chování WordPressu (KSES při ukládání komentáře se neobcházel). Pokud byly
Texy komentáře zapnuté, komentář uživatele s `unfiltered_html` může nést
surové HTML stejně jako bez Texy — to je parita s WordPressem, ne díra
pluginu.
