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

    /** Poslední kontext, který si vyžádal wp_kses_allowed_html(). */
    public static string $lastKsesContext = '';

    public static function reset(): void
    {
        self::$caps = [];
        self::$kses = [];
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

function get_locale(): string
{
    return $GLOBALS['wp_texy_test_locale'] ?? 'cs_CZ';
}
