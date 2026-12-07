<?php

declare(strict_types=1);

/**
 * Bootstrap testů.
 *
 * Testy běží bez WordPressu. Náhrady WP API jsou záměrně minimální
 * a dají se z testů řídit přes WpTexyStubs.
 */

require __DIR__ . '/../vendor/autoload.php';

/**
 * Řídicí bod náhrad WordPress API.
 */
final class WpTexyStubs
{
    /** @var array<int, list<string>>  ID uživatele => capability */
    public static array $caps = [];

    /** @var array<string, array<string, mixed>>  KSES kontext => whitelist */
    public static array $kses = [];

    /** @var array<string, mixed>  option => hodnota */
    public static array $options = [];

    /** @var array<int, array<string, mixed>>  post ID => meta */
    public static array $meta = [];

    /** Obrazovka administrace, kterou vidí get_current_screen(). */
    public static mixed $screen = null;

    /** Poslední kontext, který si vyžádal wp_kses_allowed_html(). */
    public static string $lastKsesContext = '';

    public static function reset(): void
    {
        self::$caps = [];
        self::$kses = [];
        self::$options = [];
        self::$meta = [];
        self::$screen = null;
        self::$lastKsesContext = '';
    }
}

function user_can(mixed $user, string $cap, mixed ...$args): bool
{
    return in_array($cap, WpTexyStubs::$caps[(int) $user] ?? [], true);
}

function current_user_can(string $cap): bool
{
    return user_can(1, $cap);
}

function wp_kses_allowed_html(string $context = 'post'): array
{
    WpTexyStubs::$lastKsesContext = $context;

    return WpTexyStubs::$kses[$context] ?? [];
}

function get_current_screen(): mixed
{
    return WpTexyStubs::$screen;
}

function is_admin(): bool
{
    return false;
}

function get_locale(): string
{
    return $GLOBALS['wp_texy_test_locale'] ?? 'cs_CZ';
}

function get_option(string $option, mixed $default = false): mixed
{
    return WpTexyStubs::$options[$option] ?? $default;
}

function update_option(string $option, mixed $value, mixed $autoload = null): bool
{
    WpTexyStubs::$options[$option] = $value;

    return true;
}

function delete_option(string $option): bool
{
    unset(WpTexyStubs::$options[$option]);

    return true;
}

function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed
{
    return WpTexyStubs::$meta[$post_id][$key] ?? '';
}

function update_post_meta(int $post_id, string $meta_key, mixed $meta_value): mixed
{
    WpTexyStubs::$meta[$post_id][$meta_key] = $meta_value;

    return true;
}

function delete_post_meta(int $post_id, string $meta_key, mixed $meta_value = ''): bool
{
    unset(WpTexyStubs::$meta[$post_id][$meta_key]);

    return true;
}

function get_posts(array $args = []): array
{
    return [];
}

function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false
{
    return json_encode($value, $flags, $depth);
}

function wp_unslash(mixed $value): mixed
{
    return is_string($value) ? stripslashes($value) : $value;
}
