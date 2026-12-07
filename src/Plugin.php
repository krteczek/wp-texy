<?php

declare(strict_types=1);

namespace WpTexy;

use Throwable;
use WpTexy\Admin\SettingsPage;

defined('ABSPATH') || exit;

/**
 * Vstupní bod pluginu WP Texy!.
 *
 * Drží WordPress integraci: filtry obsahu, příznak Texy, vypnutí editorů,
 * metabox, uložení politiky a cache.
 *
 * Pravidla:
 * - plné vykreslení jen na detailu příspěvku; archivy dostanou textový výpis
 *   bez surové Texy syntaxe (plné vykreslení archivů přijde s cache),
 * - KSES se obchází jen pro požadavek, který ukládá označený Texy zdroj,
 * - politika se ukládá k příspěvku jako snapshot a render ji jen čte.
 */
final class Plugin
{
    public const POST_TYPES_FILTER = 'wp_texy_post_types';

    public const VERSION_OPTION = 'wp_texy_version';

    private static bool $booted = false;

    private static ?self $instance = null;

    private Settings $settings;

    private Cache $cache;

    private Renderer $renderer;

    private function __construct()
    {
        $this->settings = new Settings();
        $this->cache = new Cache();
        $this->renderer = new Renderer();
    }

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;
        self::$instance = new self();
        self::$instance->registerHooks();
    }

    /**
     * Instance pluginu (pro CLI a navazující pluginy).
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::boot();
        }

        assert(self::$instance instanceof self);

        return self::$instance;
    }

    private function registerHooks(): void
    {
        add_action('init', [$this, 'loadTextdomain']);
        add_action('init', [$this, 'maybeUpgrade'], 1);
        add_action('init', [$this, 'maybeDisableKses'], 99);
        add_action('plugins_loaded', [$this, 'announce']);
        add_action('wp', [$this, 'disableTypographyFilters'], 1);
        add_filter('the_content', [$this, 'filterContent'], 9);
        add_filter('the_excerpt', [$this, 'filterExcerpt'], 9);
        add_filter('use_block_editor_for_post_type', [$this, 'disableBlockEditor'], 10, 2);
        add_filter('user_can_richedit', [$this, 'disableRichEdit']);
        add_filter('wp_editor_settings', [$this, 'texyEditorSettings'], 10, 2);
        add_action('current_screen', [$this, 'disableMediaButtons']);
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'saveMetaBox'], 10, 3);
        add_action('save_post', [$this, 'ensurePolicy'], 20);
        add_filter('rest_pre_dispatch', [$this, 'restDisableTypography'], 10, 3);

        if (is_admin()) {
            (new SettingsPage($this->settings, $this->cache))->register();
        }

        if (defined('WP_CLI') && WP_CLI) {
            Cli::register($this);
        }
    }

    public function loadTextdomain(): void
    {
        load_plugin_textdomain(
            'wp-texy',
            false,
            dirname(plugin_basename(WP_TEXY_FILE)) . '/languages',
        );
    }

    public function announce(): void
    {
        do_action('wp_texy_loaded', WP_TEXY_API_VERSION);
    }

    /**
     * Po upgradu pluginu zneplatní cache (změna enginu nebo šablony výstupu).
     */
    public function maybeUpgrade(): void
    {
        if (get_option(self::VERSION_OPTION) === WP_TEXY_VERSION) {
            return;
        }

        $this->cache->bumpEpoch();
        update_option(self::VERSION_OPTION, WP_TEXY_VERSION, false);
    }

    /**
     * Texy post typy z nastavení, rozšiřitelné filtrem.
     *
     * @return list<string>
     */
    public function texyPostTypes(): array
    {
        $types = apply_filters(self::POST_TYPES_FILTER, $this->settings->postTypes());

        if (!is_array($types)) {
            return $this->settings->postTypes();
        }

        $filtered = array_values(array_filter($types, 'is_string'));

        return $filtered === [] ? $this->settings->postTypes() : $filtered;
    }

    /**
     * Plné HTML jen na detailu; archiv dostane textový výpis.
     */
    public function filterContent(string $content): string
    {
        $post = get_post();

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return $content;
        }

        $source = $post->post_content;
        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $policy = $this->policyForPost($post);

        if ($this->isArchiveView()) {
            return $this->renderer->excerpt(
                $source,
                $policy,
                $locale,
                (int) $this->settings->get('excerpt_words'),
                $config,
            );
        }

        $fingerprint = $this->cache->fingerprint($source, $policy, $locale, $config);
        $cached = $this->cache->get($post->ID, $fingerprint);

        if ($cached !== null) {
            return $cached;
        }

        $html = $this->renderSafely($source, $policy, $locale, $config);
        $this->cache->put($post->ID, $fingerprint, $html);

        return $html;
    }

    /**
     * Explicitní výpis může být také Texy zdroj; převede se na text.
     */
    public function filterExcerpt(string $excerpt): string
    {
        $post = get_post();

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return $excerpt;
        }

        $source = trim($post->post_excerpt);

        if ($source === '') {
            return $excerpt;
        }

        return $this->renderer->excerpt(
            $source,
            $this->policyForPost($post),
            $this->locale(),
            (int) $this->settings->get('excerpt_words'),
            $this->settings->renderConfig(),
        );
    }

    /**
     * Gutenberg nesmí Texy zdroj interpretovat jako bloky.
     */
    public function disableBlockEditor(bool $useBlockEditor, string $postType): bool
    {
        return in_array($postType, $this->texyPostTypes(), true) ? false : $useBlockEditor;
    }

    /**
     * TinyMCE by Texy zdroj přeformátoval; v Texy režimu zůstane textarea.
     */
    public function disableRichEdit(bool $canRichEdit): bool
    {
        return $this->isTexyEditorScreen() ? false : $canRichEdit;
    }

    /**
     * Vypne i QuickTags a tlačítko médií — obojí vkládá do zdroje HTML.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function texyEditorSettings(array $settings, string $editorId): array
    {
        if ($editorId !== 'content' || !$this->isTexyEditorScreen()) {
            return $settings;
        }

        $settings['tinymce'] = false;
        $settings['quicktags'] = false;
        $settings['media_buttons'] = false;

        return $settings;
    }

    /**
     * Tlačítko „Přidat médium“ vkládá HTML; v Texy editoru nemá co dělat.
     */
    public function disableMediaButtons(): void
    {
        if ($this->isTexyEditorScreen()) {
            remove_all_actions('media_buttons');
        }
    }

    /**
     * Odstraní typografické filtry, které by Texy výstup přeformátovaly.
     *
     * Odstraňuje se před během `the_content` (na `wp`), protože odebrání
     * filtru uprostřed řetězu WordPress nebere v potaz. Platí jen pro
     * požadavek, který zobrazuje Texy příspěvek; na konci se obnoví.
     */
    public function disableTypographyFilters(): void
    {
        if (!is_singular()) {
            return;
        }

        $post = get_queried_object();

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return;
        }

        remove_filter('the_content', 'wpautop', 10);
        remove_filter('the_content', 'wptexturize', 10);

        add_action('shutdown', [$this, 'restoreTypographyFilters']);
    }

    /**
     * REST `content.rendered` neprochází akcí `wp`, takže filtry odpojit tady.
     * Týká se jen požadavku na jediný Texy příspěvek; seznamy zůstávají beze změny.
     */
    public function restDisableTypography(mixed $result, mixed $server, mixed $request): mixed
    {
        if (!$request instanceof \WP_REST_Request) {
            return $result;
        }

        $route = $request->get_route();

        if (preg_match('~^/wp/v2/[a-z0-9_-]+/(\d+)$~', $route, $matches) !== 1) {
            return $result;
        }

        $post = get_post((int) $matches[1]);

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return $result;
        }

        remove_filter('the_content', 'wpautop', 10);
        remove_filter('the_content', 'wptexturize', 10);

        add_action('shutdown', [$this, 'restoreTypographyFilters']);

        return $result;
    }

    /**
     * Obnovení filtrů (i při chybě v renderu) — požadavek končí, stav se vrací.
     */
    public function restoreTypographyFilters(): void
    {
        if (!has_filter('the_content', 'wpautop')) {
            add_filter('the_content', 'wpautop', 10);
        }

        if (!has_filter('the_content', 'wptexturize')) {
            add_filter('the_content', 'wptexturize', 10);
        }
    }

    /**
     * KSES by ořezal HTML uvnitř Texy zdroje (ukázky kódu).
     * Obchází se jen pro požadavek s platným nonce, který ukládá Texy zdroj.
     */
    public function maybeDisableKses(): void
    {
        if (!$this->requestMarksTexy()) {
            return;
        }

        remove_filter('content_save_pre', 'wp_filter_post_kses');
        remove_filter('excerpt_save_pre', 'wp_filter_post_kses');
    }

    public function addMetaBox(): void
    {
        foreach ($this->texyPostTypes() as $postType) {
            add_meta_box(
                'wp-texy',
                __('Texy!', 'wp-texy'),
                [$this, 'renderMetaBox'],
                $postType,
                'side',
                'high',
            );
        }
    }

    public function renderMetaBox(\WP_Post $post): void
    {
        wp_nonce_field('wp_texy_save', 'wp_texy_nonce');

        $isNew = $post->post_status === 'auto-draft';
        $checked = $isNew || PostMeta::isTexy($post->ID);

        printf(
            '<label><input type="checkbox" name="_wp_texy" value="1"%s> %s</label>',
            $checked ? ' checked="checked"' : '',
            esc_html__('Zpracovat jako Texy!', 'wp-texy'),
        );
    }

    public function saveMetaBox(int $postId, \WP_Post $post, bool $update): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_autosave($postId) !== false || wp_is_post_revision($postId) !== false) {
            return;
        }

        if (!in_array($post->post_type, $this->texyPostTypes(), true)) {
            return;
        }

        $nonce = isset($_POST['wp_texy_nonce']) && is_string($_POST['wp_texy_nonce'])
            ? $_POST['wp_texy_nonce']
            : '';

        if ($nonce === '' || wp_verify_nonce($nonce, 'wp_texy_save') === false) {
            return;
        }

        if (!current_user_can('edit_post', $postId)) {
            return;
        }

        $isTexy = isset($_POST['_wp_texy']) && $_POST['_wp_texy'] === '1';

        PostMeta::set($postId, $isTexy);

        if (!$isTexy) {
            PolicyStore::delete($postId);
            $this->cache->forget($postId);
        }
    }

    /**
     * Po uložení vyhodnotí politiku podle autora, uloží snapshot a zahřeje cache.
     */
    public function ensurePolicy(int $postId): void
    {
        if (!PostMeta::isTexy($postId)) {
            return;
        }

        $post = get_post($postId);

        if (!$post instanceof \WP_Post) {
            return;
        }

        $policy = wp_texy_policy(['author_id' => (int) $post->post_author]);
        $stored = PolicyStore::forPost($postId);

        if ($stored !== null && $stored->fingerprint() === $policy->fingerprint()) {
            return;
        }

        PolicyStore::store($postId, $policy);

        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $source = $post->post_content;
        $html = $this->renderSafely($source, $policy, $locale, $config);

        $this->cache->put(
            $postId,
            $this->cache->fingerprint($source, $policy, $locale, $config),
            $html,
        );
    }

    /**
     * Přebuduje cache všech Texy příspěvků. Vrací počet.
     */
    public function rebuildCache(): int
    {
        $count = 0;

        foreach ($this->cache->texyPostIds() as $postId) {
            $this->ensurePolicy($postId);
            $count++;
        }

        return $count;
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function cache(): Cache
    {
        return $this->cache;
    }

    private function policyForPost(\WP_Post $post): Policy
    {
        return PolicyStore::forPost($post->ID)
            ?? wp_texy_policy(['author_id' => (int) $post->post_author]);
    }

    private function renderSafely(string $source, Policy $policy, string $locale, RenderConfig $config): string
    {
        try {
            return $this->renderer->render($source, $policy, $locale, $config);
        } catch (Throwable $error) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log(sprintf(
                    'WP Texy!: render selhal (%s): %s',
                    $error::class,
                    $error->getMessage(),
                ));
            }

            return Renderer::fallback($source);
        }
    }

    private function requestMarksTexy(): bool
    {
        if (!isset($_POST['_wp_texy']) || $_POST['_wp_texy'] !== '1') {
            return false;
        }

        $nonce = isset($_POST['wp_texy_nonce']) && is_string($_POST['wp_texy_nonce'])
            ? $_POST['wp_texy_nonce']
            : '';

        return $nonce !== '' && wp_verify_nonce($nonce, 'wp_texy_save') !== false;
    }

    private function isArchiveView(): bool
    {
        return (is_archive() || is_home() || is_search()) && !is_feed();
    }

    /**
     * Jsme na obrazovce editoru Texy post typu?
     */
    private function isTexyEditorScreen(): bool
    {
        if (!function_exists('get_current_screen')) {
            return false;
        }

        $screen = get_current_screen();

        if ($screen === null) {
            return false;
        }

        return in_array($screen->post_type, $this->texyPostTypes(), true);
    }

    private function locale(): string
    {
        return function_exists('get_locale') ? (string) get_locale() : Renderer::DEFAULT_LOCALE;
    }
}
