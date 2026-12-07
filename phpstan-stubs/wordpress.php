<?php

/**
 * Náhrady WordPress funkcí pro PHPStan.
 * Signatury odpovídají WordPressu; těla jsou prázdná, jde jen o analýzu.
 */

/**
 * @param array<array-key, mixed>|callable|string $callback
 * @phpstan-impure
 */
function add_action(string $hook_name, array|callable|string $callback, int $priority = 10, int $accepted_args = 1): true
{
    return true;
}

/**
 * @phpstan-impure
 */
function do_action(string $hook_name, mixed ...$arg): void
{
}

/**
 * @phpstan-impure
 */
function load_plugin_textdomain(string $domain, bool|string $deprecated = false, string $plugin_rel_path = ''): bool
{
    return true;
}

function plugin_basename(string $file): string
{
    return '';
}

function plugin_dir_path(string $file): string
{
    return '';
}

function current_user_can(string $capability, mixed ...$args): bool
{
    return false;
}

function user_can(mixed $user, string $capability, mixed ...$args): bool
{
    return false;
}

/**
 * @return array<string, mixed>
 */
function wp_kses_allowed_html(string $context = 'post'): array
{
    return [];
}

function esc_html(string $text): string
{
    return '';
}

function __(string $text, string $domain = 'default'): string
{
    return '';
}

function esc_html__(string $text, string $domain = 'default'): string
{
    return '';
}

/**
 * @param array<array-key, mixed>|callable|string $callback
 * @phpstan-impure
 */
function add_filter(string $hook_name, array|callable|string $callback, int $priority = 10, int $accepted_args = 1): true
{
    return true;
}

/**
 * @param array<array-key, mixed>|callable|string $callback
 * @phpstan-impure
 */
function remove_filter(string $hook_name, array|callable|string $callback, int $priority = 10): bool
{
    return true;
}

/**
 * @param array<array-key, mixed>|callable|string|false $callback
 */
function has_filter(string $hook_name, array|callable|string|false $callback = false): bool
{
    return false;
}

function apply_filters(string $hook_name, mixed $value, mixed ...$args): mixed
{
    return $value;
}

/**
 * @phpstan-impure
 */
function add_meta_box(string $id, string $title, callable $callback, string $screen, string $context = 'advanced', string $priority = 'default'): void
{
}

/**
 * @phpstan-impure
 */
function wp_nonce_field(string|int $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true): string
{
    return '';
}

function wp_verify_nonce(string $nonce, string|int $action = -1): mixed
{
    return false;
}

function checked(mixed $checked, mixed $current = true, bool $display = true): string
{
    return '';
}

function get_post(): mixed
{
    return null;
}

function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed
{
    return '';
}

/**
 * @phpstan-impure
 */
function update_post_meta(int $post_id, string $meta_key, mixed $meta_value): mixed
{
    return true;
}

function get_current_screen(): mixed
{
    return null;
}

function get_queried_object(): mixed
{
    return null;
}

/**
 * @param string|list<string> $post_types
 */
function is_singular(string|array $post_types = ''): bool
{
    return false;
}

function is_archive(): bool
{
    return false;
}

function is_home(): bool
{
    return false;
}

function is_search(): bool
{
    return false;
}

/**
 * @param string|list<string> $feeds
 */
function is_feed(string|array $feeds = ''): bool
{
    return false;
}

function wp_is_post_autosave(int $post_id): mixed
{
    return false;
}

function wp_is_post_revision(int $post_id): mixed
{
    return false;
}

class WP_Post
{
    public int $ID = 0;

    public string $post_author = '0';

    public string $post_content = '';

    public string $post_excerpt = '';

    public string $post_type = 'post';

    public string $post_status = 'draft';
}

class WP_Screen
{
    public string $post_type = '';
}
