<?php

declare(strict_types=1);

namespace WpTexy;

defined('ABSPATH') || exit;

/**
 * Vstupní bod pluginu WP Texy!.
 *
 * Drží WordPress integraci: filtry obsahu, příznak Texy, vypnutí editorů
 * a metabox. Bezpečnostní rozhodnutí dělá politika (Policy) a renderer.
 *
 * Pravidla:
 * - plné vykreslení jen na detailu příspěvku; archivy dostanou textový výpis
 *   bez surové Texy syntaxe (plné vykreslení archivů přijde s cache),
 * - KSES se obchází jen pro požadavek, který ukládá označený Texy zdroj,
 * - politika se odvozuje od autora obsahu, nikdy od návštěvníka.
 */
final class Plugin
{
    public const POST_TYPES_FILTER = 'wp_texy_post_types';

    /** Výchozí Texy post typy: jen články. */
    public const DEFAULT_POST_TYPES = ['post'];

    private static bool $booted = false;

    private static ?self $instance = null;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;
        self::$instance = new self();
        self::$instance->registerHooks();
    }

    private function registerHooks(): void
    {
        add_action('init', [$this, 'loadTextdomain']);
        add_action('plugins_loaded', [$this, 'announce']);
        add_action('init', [$this, 'maybeDisableKses'], 99);
        add_action('wp', [$this, 'disableTypographyFilters'], 1);
        add_filter('the_content', [$this, 'filterContent'], 9);
        add_filter('the_excerpt', [$this, 'filterExcerpt'], 9);
        add_filter('use_block_editor_for_post_type', [$this, 'disableBlockEditor'], 10, 2);
        add_filter('user_can_richedit', [$this, 'disableRichEdit']);
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'saveMetaBox'], 10, 3);
    }

    public function loadTextdomain(): void
    {
        load_plugin_textdomain(
            'wp-texy',
            false,
            dirname(plugin_basename(WP_TEXY_FILE)) . '/languages',
        );
    }

    /**
     * Oznámí, že je WP Texy! načtena a veřejné API je dostupné.
     */
    public function announce(): void
    {
        do_action('wp_texy_loaded', WP_TEXY_API_VERSION);
    }

    /**
     * Texy post typy. Filtrem jde rozšířit, ale jen o existující typy.
     *
     * @return list<string>
     */
    public function texyPostTypes(): array
    {
        $types = apply_filters(self::POST_TYPES_FILTER, self::DEFAULT_POST_TYPES);

        if (!is_array($types)) {
            return self::DEFAULT_POST_TYPES;
        }

        $types = array_values(array_filter($types, 'is_string'));

        return $types === [] ? self::DEFAULT_POST_TYPES : $types;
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
        $context = ['author_id' => (int) $post->post_author];

        if ($this->isArchiveView()) {
            return (new Renderer())->excerpt($source, wp_texy_policy($context), $this->locale());
        }

        return wp_texy_render($source, $context);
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

        $context = ['author_id' => (int) $post->post_author];

        return (new Renderer())->excerpt($source, wp_texy_policy($context), $this->locale());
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
        if (!function_exists('get_current_screen')) {
            return $canRichEdit;
        }

        $screen = get_current_screen();

        if ($screen === null) {
            return $canRichEdit;
        }

        return in_array($screen->post_type, $this->texyPostTypes(), true)
            ? false
            : $canRichEdit;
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
    }

    /**
     * Je požadavek uložení Texy zdroje? Rozhoduje nonce a pole z metaboxu.
     */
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

    private function locale(): string
    {
        return function_exists('get_locale') ? (string) get_locale() : Renderer::DEFAULT_LOCALE;
    }
}
