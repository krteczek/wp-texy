<?php

declare(strict_types=1);

/**
 * Bootstrap testů.
 *
 * Testy běží bez WordPressu. Náhrady WP API jsou záměrně minimální
 * a dají se z testů řídit přes WpTexyStubs.
 */

// Plugin.php má `defined('ABSPATH') || exit;`. Bez konstanty by autoload
// ukončil celý testovací proces, takže musí být definována ještě před načtením tříd.
if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . '/');
}

if (!defined('WP_TEXY_FILE')) {
    define('WP_TEXY_FILE', dirname(__DIR__) . '/texy.php');
}

require __DIR__ . '/../vendor/autoload.php';

if (!class_exists('WP_Post')) {
    /**
     * Minimální náhrada WP_Post pro testy.
     */
    class WP_Post
    {
        public int $ID = 0;

        public int $post_author = 0;

        public string $post_content = '';

        public string $post_content_filtered = '';

        public int $post_parent = 0;

        public string $post_excerpt = '';

        public string $post_type = 'post';

        public string $post_status = 'publish';
    }
}

/**
 * Řídicí bod náhrad WordPress API.
 */
final class WpTexyStubs
{
    /** @var array<int, list<string>>  ID uživatele => capability */
    public static array $caps = [];

    /** Aktuální uživatel pro current_user_can() a get_current_user_id(). */
    public static int $currentUserId = 1;

    /** Vrací wp_is_post_autosave(). */
    public static bool $isAutosave = false;

    /** Vrací wp_is_post_revision(). */
    public static bool $isRevision = false;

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

    /** Aktuální příspěvek, který vidí get_post() a get_queried_object(). */
    public static mixed $post = null;

    /** Vrací post_password_required(). */
    public static bool $passwordRequired = false;

    public static bool $isArchive = false;

    public static bool $isSingular = true;

    public static bool $isHome = false;

    public static bool $isSearch = false;

    public static bool $isFeed = false;

    /** @var array<string, string> Co vrací wp_get_current_commenter(). */
    public static array $commenter = [];

    public static bool $isPreview = false;

    /** @var list<int>  Co vrací get_posts(). */
    public static array $postIds = [];

    /** Vrací wp_verify_nonce(). */
    public static bool $nonceValid = true;

    /** @var list<string|int>  Akce, se kterými se ověřoval nonce. */
    public static array $nonceActions = [];

    /** @var list<string>  Hooky, ze kterých testovaný kód odstranil filtr. */
    public static array $removedFilters = [];

    /** @var list<string>  Filtry, které se mají tvářit jako již odstraněné. */
    public static array $notRemovedFilters = [];

    /** @var array<string, list<array{callback: mixed, priority: int, accepted: int}>> */
    public static array $filters = [];

    public static bool $isMultisite = false;

    public static bool $networkActive = false;

    /** @var list<int> */
    public static array $siteIds = [];

    /** @var list<int> */
    public static array $switchedSites = [];

    /** @var list<string> */
    public static array $deletedMetaKeys = [];

    public static int $wptexturizeCalls = 0;

    public static int $wpautopCalls = 0;

    /** @var list<string>  Pořadí ručně aplikovaných typografických filtrů. */
    public static array $typographyOrder = [];

    /** @var list<string>  Meta klíče, jejichž zápis má hodit výjimku (chyba DB). */
    public static array $throwOnMetaWriteKeys = [];

    /** @var list<string>  Meta klíče, jejichž první zápis hodí výjimku, další projdou. */
    public static array $throwOnceOnMetaWriteKeys = [];

    /** @var list<string>  Meta klíče, jejichž čtení má hodit výjimku (chyba DB). */
    public static array $throwOnMetaReadKeys = [];

    public static function reset(): void
    {
        self::$caps = [];
        self::$currentUserId = 1;
        self::$isAutosave = false;
        self::$isRevision = false;
        self::$kses = [];
        self::$options = [];
        self::$meta = [];
        self::$screen = null;
        self::$lastKsesContext = '';
        self::$post = null;
        self::$passwordRequired = false;
        self::$isArchive = false;
        self::$isSingular = true;
        self::$isHome = false;
        self::$isSearch = false;
        self::$isFeed = false;
        self::$commenter = [];
        self::$isPreview = false;
        self::$postIds = [];
        self::$nonceValid = true;
        self::$nonceActions = [];
        self::$removedFilters = [];
        self::$notRemovedFilters = [];
        self::$filters = [];
        self::$isMultisite = false;
        self::$networkActive = false;
        self::$siteIds = [];
        self::$switchedSites = [];
        self::$deletedMetaKeys = [];
        self::$wptexturizeCalls = 0;
        self::$wpautopCalls = 0;
        self::$typographyOrder = [];
        self::$throwOnMetaWriteKeys = [];
        self::$throwOnceOnMetaWriteKeys = [];
        self::$throwOnMetaReadKeys = [];
    }
}

function add_action(string $hook_name, mixed $callback, int $priority = 10, int $accepted_args = 1): void
{
}

function add_filter(string $hook_name, mixed $callback, int $priority = 10, int $accepted_args = 1): void
{
    WpTexyStubs::$filters[$hook_name][] = [
        'callback' => $callback,
        'priority' => $priority,
        'accepted' => $accepted_args,
    ];
}

function remove_filter(string $hook_name, mixed $callback, int $priority = 10): bool
{
    WpTexyStubs::$removedFilters[] = $hook_name;
    $key = $hook_name . '|' . (is_string($callback) ? $callback : 'callable') . '|' . $priority;

    return !in_array($key, WpTexyStubs::$notRemovedFilters, true);
}

function remove_all_actions(string $hook_name, int|false $priority = false): void
{
}

function has_filter(string $hook_name, mixed $callback = false): bool
{
    return false;
}

function do_action(string $hook_name, mixed ...$args): void
{
}

function apply_filters(string $hook_name, mixed $value, mixed ...$args): mixed
{
    $entries = WpTexyStubs::$filters[$hook_name] ?? [];

    usort(
        $entries,
        static fn (array $a, array $b): int => $a['priority'] <=> $b['priority'],
    );

    foreach ($entries as $entry) {
        $callArgs = array_merge(
            [$value],
            array_slice($args, 0, max(0, $entry['accepted'] - 1)),
        );
        $value = call_user_func_array($entry['callback'], $callArgs);
    }

    return $value;
}

function user_can(mixed $user, string $cap, mixed ...$args): bool
{
    return in_array($cap, WpTexyStubs::$caps[(int) $user] ?? [], true);
}

function current_user_can(string $cap, mixed ...$args): bool
{
    return user_can(WpTexyStubs::$currentUserId, $cap);
}

function get_current_user_id(): int
{
    return WpTexyStubs::$currentUserId;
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

/**
 * Minimální náhrada wp_kses_post() pro unit testy.
 *
 * Reálný WordPress uplatní celý post allow-list; zde stačí odstranit
 * spustitelný obsah a nebezpečné atributy, aby testy rozlišily sanitizaci
 * od escapování a ověřily zachování běžného HTML.
 */
function wp_kses_post(string $data): string
{
    $data = preg_replace('~<(script|style)\b[^>]*>.*?(?:</\1>|$)~is', '', $data) ?? $data;
    $data = preg_replace('~\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $data) ?? $data;
    $data = preg_replace(
        '~\s+(?:href|src)\s*=\s*(?:"\s*(?:javascript|vbscript|data):[^"]*"|\'\s*(?:javascript|vbscript|data):[^\']*\')~i',
        '',
        $data,
    ) ?? $data;

    return $data;
}

function get_post(mixed $post = null): mixed
{
    $current = WpTexyStubs::$post;

    if ($post instanceof WP_Post) {
        return $post;
    }

    if (is_int($post) && $post > 0) {
        return $current instanceof WP_Post && $current->ID === $post ? $current : null;
    }

    return $current;
}

function get_queried_object(): mixed
{
    return WpTexyStubs::$post;
}

function post_password_required(mixed $post = null): bool
{
    return WpTexyStubs::$passwordRequired;
}

function is_singular(string|array $post_types = ''): bool
{
    return WpTexyStubs::$isSingular;
}

function is_archive(): bool
{
    return WpTexyStubs::$isArchive;
}

function is_home(): bool
{
    return WpTexyStubs::$isHome;
}

function is_search(): bool
{
    return WpTexyStubs::$isSearch;
}

function is_feed(string|array $feeds = ''): bool
{
    return WpTexyStubs::$isFeed;
}

function is_preview(): bool
{
    return WpTexyStubs::$isPreview;
}

if (!class_exists('wpdb')) {
    /** Minimální náhrada wpdb pro přesný lookup cizího Texy zdroje. */
    class wpdb
    {
        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        public static mixed $result = null;

        /** @var list<object> Řádky pro get_results() (přestavba indexu hashů). */
        public static array $rows = [];

        /** @var list<string> */
        public static array $queries = [];

        public function prepare(string $query, mixed ...$args): string
        {
            foreach ($args as $arg) {
                $query = preg_replace('/%s/', "'" . str_replace("'", "''", (string) $arg) . "'", $query, 1) ?? $query;
            }

            return $query;
        }

        public function get_var(string $query): mixed
        {
            self::$queries[] = $query;

            return self::$result;
        }

        /** @return list<object> */
        public function get_results(string $query): array
        {
            self::$queries[] = $query;

            return self::$rows;
        }
    }
}

function wp_filter_post_kses(string $content): string
{
    return wp_kses_post($content);
}

function is_admin(): bool
{
    return false;
}

function is_multisite(): bool
{
    return WpTexyStubs::$isMultisite;
}

function is_plugin_active_for_network(string $plugin): bool
{
    return WpTexyStubs::$networkActive;
}

function plugin_basename(string $file): string
{
    return 'wp-texy/texy.php';
}

function get_sites(array $args = []): array
{
    return WpTexyStubs::$siteIds;
}

function switch_to_blog(int $siteId): bool
{
    WpTexyStubs::$switchedSites[] = $siteId;

    return true;
}

function restore_current_blog(): bool
{
    return true;
}

function delete_post_meta_by_key(string $key): bool
{
    WpTexyStubs::$deletedMetaKeys[] = $key;

    return true;
}

/** @return array<string, string> */
function wp_get_current_commenter(): array
{
    return WpTexyStubs::$commenter;
}

function get_locale(): string
{
    return $GLOBALS['wp_texy_test_locale'] ?? 'cs_CZ';
}

function wp_is_post_autosave(int $post_id): bool
{
    return WpTexyStubs::$isAutosave;
}

function wp_is_post_revision(int $post_id): bool
{
    return WpTexyStubs::$isRevision;
}

function wp_verify_nonce(string $nonce, string|int $action = -1): mixed
{
    WpTexyStubs::$nonceActions[] = $action;

    return WpTexyStubs::$nonceValid ? 1 : false;
}

function wptexturize(string $text, bool $reset = false): string
{
    WpTexyStubs::$wptexturizeCalls++;
    WpTexyStubs::$typographyOrder[] = 'wptexturize';

    return $text;
}

function wpautop(string $text, bool $br = true): string
{
    WpTexyStubs::$wpautopCalls++;
    WpTexyStubs::$typographyOrder[] = 'wpautop';

    return $text;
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
    if (in_array($key, WpTexyStubs::$throwOnMetaReadKeys, true)) {
        throw new RuntimeException('Simulovaná chyba čtení meta.');
    }

    return WpTexyStubs::$meta[$post_id][$key] ?? '';
}

function update_post_meta(int $post_id, string $meta_key, mixed $meta_value): mixed
{
    if (in_array($meta_key, WpTexyStubs::$throwOnMetaWriteKeys, true)) {
        throw new RuntimeException('Simulovaná chyba zápisu meta.');
    }

    $onceIndex = array_search($meta_key, WpTexyStubs::$throwOnceOnMetaWriteKeys, true);

    if ($onceIndex !== false) {
        unset(WpTexyStubs::$throwOnceOnMetaWriteKeys[$onceIndex]);

        throw new RuntimeException('Simulovaná přechodná chyba zápisu meta.');
    }

    // WordPress v update_metadata() volá wp_unslash(); náhrada se chová stejně,
    // aby testy odhalily hodnoty uložené bez wp_slash().
    WpTexyStubs::$meta[$post_id][$meta_key] = wp_unslash($meta_value);

    return true;
}

function delete_post_meta(int $post_id, string $meta_key, mixed $meta_value = ''): bool
{
    unset(WpTexyStubs::$meta[$post_id][$meta_key]);

    return true;
}

function get_posts(array $args = []): array
{
    return WpTexyStubs::$postIds;
}

function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false
{
    return json_encode($value, $flags, $depth);
}

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

function esc_html__(string $text, string $domain = 'default'): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_url(string $url): string
{
    return $url;
}

function plugins_url(string $path = '', string $plugin = ''): string
{
    return 'https://example.test/wp-content/plugins/wp-texy/' . ltrim($path, '/');
}

function wp_slash(mixed $value): mixed
{
    if (is_string($value)) {
        return addslashes($value);
    }

    if (is_array($value)) {
        return array_map('wp_slash', $value);
    }

    return $value;
}

function wp_unslash(mixed $value): mixed
{
    return is_string($value) ? stripslashes($value) : $value;
}

function get_post_field(string $field, mixed $post = null, string $context = 'display'): mixed
{
    $post = get_post($post);

    return $post instanceof WP_Post ? ($post->$field ?? '') : '';
}

function register_rest_field(string|array $object_type, string $attribute, array $args = []): bool
{
    WpTexyStubs::$filters['rest_field:' . $attribute][] = [
        'callback' => $args,
        'priority' => 10,
        'accepted' => 1,
    ];

    return true;
}

function clean_post_cache(int $post_id): void
{
}
