<?php

/**
 * WordPress function stubs for PHPStan.
 * Signatures match WordPress; bodies are empty, this is only for analysis.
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

function wp_kses_post(string $data): string
{
    return '';
}

function force_balance_tags(string $text): string
{
    return '';
}

function strip_shortcodes(string $content): string
{
    return '';
}

function excerpt_remove_blocks(string $content): string
{
    return '';
}

function excerpt_remove_footnotes(string $content): string
{
    return '';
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

function esc_html_x(string $text, string $context, string $domain = 'default'): string
{
    return '';
}

function _n(string $single, string $plural, int $number, string $domain = 'default'): string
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
 * @phpstan-impure
 */
function remove_all_actions(string $hook_name, int|false $priority = false): true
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
function has_filter(string $hook_name, array|callable|string|false $callback = false): int|false
{
    return $callback === false ? false : 10;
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

function get_post(mixed $post = null, string $output = 'OBJECT', string $filter = 'raw'): mixed
{
    return null;
}

function get_post_field(string $field, mixed $post = null, string $context = 'display'): mixed
{
    return '';
}

function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed
{
    return '';
}

function post_password_required(mixed $post = null): bool
{
    return false;
}

function wptexturize(string $text, bool $reset = false): string
{
    return '';
}

function wpautop(string $text, bool $br = true): string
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

function is_preview(): bool
{
    return false;
}

function wp_filter_post_kses(string $content): string
{
    return '';
}

class wpdb
{
    public string $posts = '';

    public string $postmeta = '';

    /**
     * @phpstan-impure
     */
    public function prepare(string $query, mixed ...$args): string
    {
        return '';
    }

    /**
     * @phpstan-impure
     */
    public function get_var(string $query): mixed
    {
        return null;
    }

    /**
     * @phpstan-impure
     * @return list<object>|null
     */
    public function get_results(string $query): ?array
    {
        return null;
    }

    /**
     * @phpstan-impure
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where): int|false
    {
        return false;
    }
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

function get_option(string $option, mixed $default = false): mixed
{
    return $default;
}

/**
 * @phpstan-impure
 */
function update_option(string $option, mixed $value, mixed $autoload = null): bool
{
    return true;
}

/**
 * @phpstan-impure
 */
function delete_option(string $option): bool
{
    return true;
}

/**
 * @phpstan-impure
 */
function delete_post_meta(int $post_id, string $meta_key, mixed $meta_value = ''): bool
{
    return true;
}

/**
 * @param array<string, mixed> $args
 * @return array<mixed>
 */
function get_posts(array $args = []): array
{
    return [];
}

function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false
{
    return $depth > 0 ? '' : false;
}

function wp_slash(mixed $value): mixed
{
    return $value;
}

function wp_unslash(mixed $value): mixed
{
    return $value;
}

function is_admin(): bool
{
    return false;
}

function admin_url(string $path = '', string $scheme = 'admin'): string
{
    return '';
}

/**
 * @phpstan-impure
 */
function wp_safe_redirect(string $location, int $status = 302, string $x_redirect_by = 'WordPress'): bool
{
    return true;
}

/**
 * @phpstan-impure
 */
function add_options_page(string $page_title, string $menu_title, string $capability, string $menu_slug, ?callable $callback = null): string
{
    return '';
}

/**
 * @phpstan-impure
 */
function check_admin_referer(string|int $action = -1, string $query_arg = '_wpnonce'): mixed
{
    return false;
}

/**
 * @param array<string, mixed>|string|int $args
 */
function wp_die(string $message = '', string $title = '', array|string|int $args = []): void
{
}

function esc_url(string $url): string
{
    return '';
}

function plugins_url(string $path = '', string $plugin = ''): string
{
    return '';
}

function esc_textarea(string $text): string
{
    return '';
}

function esc_attr(string $text): string
{
    return '';
}

function sanitize_key(string $key): string
{
    return '';
}

/**
 * @param array<string, mixed> $args
 * @return array<mixed>
 */
function get_post_types(array $args = [], string $output = 'names'): array
{
    return [];
}

/** @return array<string, mixed> */
function wp_get_current_commenter(): array
{
    return [];
}

class WP_Error
{
}

class WP_CLI
{
    public static function add_command(string $name, callable $callable): void
    {
    }

    public static function success(string $message): void
    {
    }

    public static function log(string $message): void
    {
    }

    public static function warning(string $message): void
    {
    }

    public static function error(string $message): void
    {
    }
}

class WP_REST_Request
{
    public function get_route(): string
    {
        return '';
    }

    public function has_param(string $key): bool
    {
        return false;
    }

    public function get_param(string $key): mixed
    {
        return null;
    }
}

class WP_Hook
{
    /** @var array<int, array<int|string, array{function: mixed, accepted_args: int}>> */
    public array $callbacks = [];
}

class WP_Post
{
    public int $ID = 0;

    public string $post_author = '0';

    public string $post_content = '';

    public string $post_content_filtered = '';

    public int $post_parent = 0;

    public string $post_excerpt = '';

    public string $post_type = 'post';

    public string $post_status = 'draft';
}

class WP_Screen
{
    public string $post_type = '';
}

/**
 * @param string|list<string> $object_type
 * @param array<string, mixed> $args
 */
function register_rest_field(string|array $object_type, string $attribute, array $args = []): bool
{
    return true;
}

function clean_post_cache(int $post_id): void
{
}

/** @param array<string, mixed> $postarr */
function wp_update_post(array $postarr, bool $wpError = false): int|WP_Error
{
    return $wpError ? new WP_Error() : 0;
}
