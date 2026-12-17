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
 * - politika se ukládá k příspěvku jako snapshot a render ji jen čte; snapshot
 *   smí politiku autora jen zúžit (viz wp_texy_policy()),
 * - Texy zdroj se zpracuje dřív než bloky a oEmbed (priorita 5) a jen tehdy,
 *   když filtr dostal obsah aktuálního příspěvku.
 */
final class Plugin
{
    public const POST_TYPES_FILTER = PostTypes::FILTER;

    public const VERSION_OPTION = 'wp_texy_version';

    private static bool $booted = false;

    private static ?self $instance = null;

    private Settings $settings;

    private Cache $cache;

    /** @var list<array{hook: string, callback: string, priority: int}> */
    private array $removedTypographyFilters = [];

    /** @var list<array{hook: string, callback: string, priority: int}> */
    private array $removedExtraTypographyFilters = [];

    /** @var list<array{key: int|string, original: mixed, wrapper: string, priority: int}> */
    private array $replacedExcerptFilters = [];

    /**
     * Vykreslilo poslední volání the_content obsah přes Texy?
     * Určuje, jestli se na něj mají ručně doplnit odebrané typografické filtry.
     */
    private bool $texyRendered = false;

    private function __construct()
    {
        $this->settings = new Settings();
        $this->cache = new Cache();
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
        add_action('init', [$this, 'disableExtraTypographyFilters'], 99);
        add_action('plugins_loaded', [$this, 'announce']);
        add_action('wp', [$this, 'disableTypographyFilters'], 1);
        // Priorita 5: před do_blocks (9) a před oEmbedem (8), které by jinak
        // pracovaly nad zdrojem v Texy syntaxi.
        add_filter('the_content', [$this, 'filterContent'], 5);
        // Typografie pro ostatní obsah zůstává na místě, kde ji dělal původní wptexturize.
        add_filter('the_content', [$this, 'texturizeOtherContent'], 9);
        add_filter('the_excerpt', [$this, 'filterExcerpt'], 9);
        add_filter('the_excerpt_rss', [$this, 'filterExcerptRss'], 9);
        // Priorita 8: před make_clickable (9), které by jinak přepsalo zdroj komentáře.
        add_filter('comment_text', [$this, 'filterComment'], 8, 2);
        add_filter('term_description', [$this, 'filterTermDescription'], 9, 3);
        add_filter('use_block_editor_for_post_type', [$this, 'disableBlockEditor'], 10, 2);
        add_filter('user_can_richedit', [$this, 'disableRichEdit']);
        add_filter('wp_editor_settings', [$this, 'texyEditorSettings'], 10, 2);
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'saveMetaBox'], 10, 3);
        add_action('save_post', [$this, 'ensurePolicy'], 20);
        add_filter('rest_pre_dispatch', [$this, 'restDisableTypography'], 10, 3);

        if (is_admin()) {
            (new SettingsPage($this, $this->settings, $this->cache))->register();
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
        return PostTypes::effective($this->settings);
    }

    /**
     * Plné HTML jen na detailu; archiv dostane textový výpis.
     *
     * Běží s prioritou 5, tedy před `do_blocks` a oEmbedem. Zpracuje jen obsah
     * aktuálního příspěvku: the_content se volá i s cizími řetězci (widgety,
     * související příspěvky, obsah shortcodů) a ty se nesmí vykreslit jako Texy.
     * Typografii pro ostatní obsah doplňuje texturizeOtherContent().
     */
    public function filterContent(string $content): string
    {
        // Příznak platí jen pro jedno volání filtru the_content.
        $this->texyRendered = false;

        $post = get_post();

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return $content;
        }

        // U heslem chráněného příspěvku WordPress posílá do filtru formulář,
        // nikdy ne zdroj. Ten se nesmí přepsat renderem, jinak by obsah unikl.
        if (post_password_required($post)) {
            return $content;
        }

        if (!$this->matchesPostSource($content, $post)) {
            return $content;
        }

        $this->texyRendered = true;

        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $policy = $this->policyForPost($post);

        if ($this->isArchiveView()) {
            // Výpis se dělá z celého zdroje, ne z teaseru, který WordPress
            // už doplnil odkazem „pokračovat ve čtení“.
            return $this->renderExcerptSafely(
                $this->archiveSource($post),
                $policy,
                $locale,
                (int) $this->settings->get('excerpt_words'),
                $config,
            );
        }

        // `$content` už prošel rozdělením na <!--more--> a <!--nextpage-->.
        // Renderování `$post->post_content` by obojí zahodilo.
        $source = $content;

        if (!_wp_texy_syntax_cache_usable()) {
            // Bez verze vlastních syntaxí se cache nesmí použít.
            return $this->renderSafely($source, $policy, $locale, $config);
        }

        $fingerprint = $this->cache->fingerprint(
            $source,
            $policy,
            $locale,
            $config,
            _wp_texy_syntax_fingerprint(),
        );
        $cached = $this->cache->get($post->ID, $fingerprint);

        if ($cached !== null) {
            return $cached;
        }

        $html = $this->renderSafely($source, $policy, $locale, $config);
        $this->cache->put($post->ID, $fingerprint, $html);

        return $html;
    }

    /**
     * Zdroj pro archivní výpis: shortcody se z něj odstraní, aby se jejich
     * zápis neobjevil ve výpisu jako text.
     */
    private function archiveSource(\WP_Post $post): string
    {
        return function_exists('strip_shortcodes')
            ? strip_shortcodes($post->post_content)
            : $post->post_content;
    }

    /**
     * Doplní wptexturize na obsah, který neprošel přes Texy, i když byl
     * filtr pro tuto stránku odebrán. Běží na prioritě 9, tedy po do_blocks,
     * stejně jako dřív.
     */
    public function texturizeOtherContent(string $content): string
    {
        if ($this->texyRendered) {
            return $content;
        }

        return $this->applyRemovedTexturize($content);
    }

    /**
     * Je $content přesně ten text, který WordPress vyrobil ze zdroje tohoto příspěvku?
     *
     * Pravidlo: do Texy se smí předat jen řetězec, který se shoduje s očekávaným
     * úsekem zdroje. Proto se z $content před porovnáním nic neodstraňuje; co
     * se ověřilo, je přesně to, co se vykreslí.
     *
     * Jediná výjimka je archiv. Tam WordPress za teaser přidává odkaz „pokračovat
     * ve čtení“, jehož podobu nezná ani tento plugin (mění ji téma). Archivní
     * větev filterContent() ale $content nevykresluje, výpis se dělá ze zdroje
     * příspěvku, takže odkaz do Texy nikdy nepřijde. Tu výjimku smí používat
     * jen cesta, která $content nepoužije.
     */
    private function matchesPostSource(string $content, \WP_Post $post): bool
    {
        if ($post->post_content === '') {
            return false;
        }

        $candidate = trim($content);

        if ($candidate === '') {
            return false;
        }

        if ($this->isExpectedSegment($candidate, $post)) {
            return true;
        }

        if (!$this->isArchiveView()) {
            return false;
        }

        $teaser = $this->withoutTrailingMoreLink($candidate, $post->ID);

        return $teaser !== null && $this->isExpectedSegment($teaser, $post);
    }

    /**
     * Je $candidate shodný s jedním z tvarů, které WordPress umí vyrobit ze zdroje?
     */
    private function isExpectedSegment(string $candidate, \WP_Post $post): bool
    {
        foreach ($this->expectedSegments($post->post_content, $post->ID) as $segment) {
            if ($candidate === $segment) {
                return true;
            }

            // wp_trim_excerpt() před the_content odstraňuje shortcody.
            if (function_exists('strip_shortcodes') && $candidate === trim(strip_shortcodes($segment))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Teaser bez odkazu „pokračovat ve čtení“ na konci, nebo null.
     *
     * Používá se jen k rozhodnutí, jestli jde o obsah příspěvku, nikdy
     * k přípravě textu pro Texy.
     */
    private function withoutTrailingMoreLink(string $content, int $postId): ?string
    {
        $pattern = '~^(.*?) ?<a href="[^"]*#more-' . $postId . '" class="more-link">.*</a>$~s';

        if (preg_match($pattern, $content, $matches) !== 1) {
            return null;
        }

        return trim($matches[1]);
    }

    /**
     * Texty, které smí WordPress předat filtru the_content pro daný zdroj.
     * Všechny jsou ořezané, stejně jako porovnávaný obsah.
     *
     * Rozdělení kopíruje setup_postdata() (stránky) a get_the_content() (teaser).
     *
     * @return list<string>
     */
    private function expectedSegments(string $source, int $postId): array
    {
        $anchor = '<span id="more-' . $postId . '"></span>';

        $segments = [$source]; // REST předává celý zdroj
        $pages = [$source];

        if (str_contains($source, '<!--nextpage-->')) {
            $normalized = str_replace(
                ["\n<!--nextpage-->\n", "\n<!--nextpage-->", "<!--nextpage-->\n"],
                '<!--nextpage-->',
                $source,
            );
            $pages = explode('<!--nextpage-->', $normalized);
        }

        foreach ($pages as $page) {
            $segments[] = $page;

            if (preg_match('/<!--more(.*?)?-->/', $page, $matches) !== 1) {
                continue;
            }

            // Zbytky bloku core/more po rozdělení by jinak zůstaly v obsahu.
            $page = (string) preg_replace('/<!-- \/?wp:more(.*?) -->/', '', $page);
            $parts = explode($matches[0], $page, 2);
            $teaser = $parts[0];
            $rest = $parts[1] ?? '';

            $segments[] = $teaser;                        // archiv, wp_trim_excerpt()
            $segments[] = $teaser . $anchor . $rest;     // detail
            $segments[] = $anchor . $rest;                // <!--noteaser-->
        }

        $trimmed = [];

        foreach ($segments as $segment) {
            $segment = trim($segment);

            if ($segment !== '') {
                $trimmed[] = $segment;
            }
        }

        return $trimmed;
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

        if (post_password_required($post)) {
            return $excerpt;
        }

        $source = trim($post->post_excerpt);

        if ($source === '') {
            return $excerpt;
        }

        return $this->renderExcerptSafely(
            $source,
            $this->policyForPost($post),
            $this->locale(),
            (int) $this->settings->get('excerpt_words'),
            $this->settings->renderConfig(),
        );
    }

    /**
     * RSS výňatek se chová stejně jako `the_excerpt`.
     */
    public function filterExcerptRss(string $excerpt): string
    {
        return $this->filterExcerpt($excerpt);
    }

    /**
     * Komentáře jsou obsah návštěvníka, proto guest profil.
     */
    public function filterComment(string $commentText, mixed $comment = null): string
    {
        if ($this->settings->get('comments') !== true) {
            return $commentText;
        }

        return $this->renderGuestContent($commentText);
    }

    /**
     * Popisy kategorií a štítků jsou také veřejný obsah, proto guest profil.
     */
    public function filterTermDescription(string $description, int $termId = 0, string $taxonomy = ''): string
    {
        if ($this->settings->get('terms') !== true) {
            return $description;
        }

        return $this->renderGuestContent($description);
    }

    /**
     * Ostatní Texy výstupy nesmí projít WordPress typografií dvakrát.
     */
    public function disableExtraTypographyFilters(bool $force = false): void
    {
        if (!$force && ($this->removedExtraTypographyFilters !== [] || $this->replacedExcerptFilters !== [])) {
            return;
        }

        if ($this->settings->get('comments') === true) {
            // Texy odkazuje adresy samo; make_clickable by běželo nad zdrojem a rozbilo ho.
            $this->removeExtraFilter('comment_text', 'make_clickable', 9);
            $this->removeExtraFilter('comment_text', 'wptexturize', 10);
            $this->removeExtraFilter('comment_text', 'wpautop', 30);
        }

        if ($this->settings->get('terms') === true) {
            $this->removeExtraFilter('term_description', 'wptexturize', 10);
            $this->removeExtraFilter('term_description', 'wpautop', 10);
        }

        $this->replaceExcerptCallbacks();

        if ($this->removedExtraTypographyFilters !== [] || $this->replacedExcerptFilters !== []) {
            add_action('shutdown', [$this, 'restoreExtraTypographyFilters']);
        }
    }

    private function removeExtraFilter(string $hook, string $callback, int $priority): void
    {
        if (remove_filter($hook, $callback, $priority)) {
            $this->removedExtraTypographyFilters[] = [
                'hook' => $hook,
                'callback' => $callback,
                'priority' => $priority,
            ];
        }
    }

    /**
     * Nahradí jen funkci callbacku na původním místě, aby zůstalo zachované
     * pořadí ostatních filtrů na stejné prioritě (zejména shortcode_unautop).
     */
    private function replaceExcerptCallbacks(): void
    {
        global $wp_filter;

        $hook = $wp_filter['the_excerpt'] ?? null;

        if (!$hook instanceof \WP_Hook || !isset($hook->callbacks[10])) {
            return;
        }

        foreach ($hook->callbacks[10] as $key => $entry) {
            if (!is_array($entry) || !isset($entry['function'])) {
                continue;
            }

            $wrapper = match ($entry['function']) {
                'wptexturize' => 'filterExcerptTexturize',
                'wpautop' => 'filterExcerptAutop',
                default => null,
            };

            if ($wrapper === null) {
                continue;
            }

            $this->replacedExcerptFilters[] = [
                'key' => $key,
                'original' => $entry['function'],
                'wrapper' => $wrapper,
                'priority' => 10,
            ];

            $hook->callbacks[10][$key]['function'] = [$this, $wrapper];
        }
    }

    public function filterExcerptTexturize(string $excerpt): string
    {
        $post = get_post();

        if ($post instanceof \WP_Post && PostMeta::isTexy($post->ID)) {
            return $excerpt;
        }

        return function_exists('wptexturize') ? wptexturize($excerpt) : $excerpt;
    }

    public function filterExcerptAutop(string $excerpt): string
    {
        $post = get_post();

        if ($post instanceof \WP_Post && PostMeta::isTexy($post->ID)) {
            return $excerpt;
        }

        return function_exists('wpautop') ? wpautop($excerpt) : $excerpt;
    }

    public function restoreExtraTypographyFilters(): void
    {
        global $wp_filter;

        $hook = $wp_filter['the_excerpt'] ?? null;

        if ($hook instanceof \WP_Hook) {
            foreach ($this->replacedExcerptFilters as $filter) {
                if (isset($hook->callbacks[$filter['priority']][$filter['key']])) {
                    $hook->callbacks[$filter['priority']][$filter['key']]['function'] = $filter['original'];
                }
            }
        }

        foreach ($this->removedExtraTypographyFilters as $filter) {
            add_filter($filter['hook'], $filter['callback'], $filter['priority']);
        }

        $this->replacedExcerptFilters = [];
        $this->removedExtraTypographyFilters = [];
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
     * Odstraní typografické filtry, které by Texy výstup přeformátovaly.
     *
     * Odstraňuje se před během `the_content` (na `wp`). Ostatní obsah na
     * stejné stránce dostane stejné zpracování ručně, aby nepřišel o odstavce.
     * Na konci požadavku se filtry obnoví.
     */
    public function disableTypographyFilters(): void
    {
        if (is_feed()) {
            // Feed prochází všechny příspěvky přes `the_content`; filtry
            // odpojíme jednou, netexy obsah dostane typografii ručně.
            $this->removeTypographyFilters();

            return;
        }

        if (!is_singular()) {
            return;
        }

        $post = get_queried_object();

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return;
        }

        $this->removeTypographyFilters();
    }

    private function removeTypographyFilters(): void
    {
        if ($this->removedTypographyFilters !== []) {
            return;
        }

        $this->removedTypographyFilters = [];
        // Pořadí odpovídá standardnímu WordPress pipeline: wptexturize → wpautop.
        $this->removeTypographyFilter('the_content', 'wptexturize', 10);
        $this->removeTypographyFilter('the_content', 'wpautop', 10);

        if ($this->removedTypographyFilters !== []) {
            $removed = array_column($this->removedTypographyFilters, 'callback');

            if (in_array('wpautop', $removed, true)) {
                remove_filter('the_content', [$this, 'applyRemovedWpautop'], 10);
                add_filter('the_content', [$this, 'applyRemovedWpautop'], 10);
            }

            add_action('shutdown', [$this, 'restoreTypographyFilters']);
        }
    }

    private function removeTypographyFilter(string $hook, string $callback, int $priority): void
    {
        if (remove_filter($hook, $callback, $priority)) {
            $this->removedTypographyFilters[] = [
                'hook' => $hook,
                'callback' => $callback,
                'priority' => $priority,
            ];
        }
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

        $this->removeTypographyFilters();

        return $result;
    }

    /**
     * Obnovení filtrů (i při chybě v renderu) — požadavek končí, stav se vrací.
     */
    public function restoreTypographyFilters(): void
    {
        remove_filter('the_content', [$this, 'applyRemovedWpautop'], 10);

        foreach ($this->removedTypographyFilters as $filter) {
            add_filter($filter['hook'], $filter['callback'], $filter['priority']);
        }

        $this->removedTypographyFilters = [];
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
        wp_nonce_field('wp_texy_save_' . $post->ID, 'wp_texy_nonce');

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

        if ($nonce === '' || wp_verify_nonce($nonce, 'wp_texy_save_' . $postId) === false) {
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

        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $source = $post->post_content;

        $current = wp_texy_policy(['author_id' => (int) $post->post_author]);
        $stored = PolicyStore::forPost($postId);
        $policy = $current;

        if ($stored !== null && $stored->fingerprint() === $current->fingerprint()) {
            // Definice politiky se nezměnila, u příspěvku zůstává jeho snapshot.
            $policy = $stored;
        } else {
            PolicyStore::store($postId, $policy);
        }

        if (!_wp_texy_syntax_cache_usable()) {
            // Stará cache by mohla být z jiné verze syntaxí; nikdy ji nepoužij.
            $this->cache->forget($postId);

            return;
        }

        $fingerprint = $this->cache->fingerprint(
            $source,
            $policy,
            $locale,
            $config,
            _wp_texy_syntax_fingerprint(),
        );

        if ($this->cache->get($postId, $fingerprint) !== null) {
            return;
        }

        // Cache se doplní i tehdy, když se politika nezměnila. Bez toho by
        // `wp texy cache rebuild` po flushi nic nepřegeneroval.
        $html = $this->renderSafely($source, $policy, $locale, $config);
        $this->cache->put($postId, $fingerprint, $html);
    }

    /**
     * Přebuduje cache všech Texy příspěvků. Vrací počet.
     */
    public function rebuildCache(): int
    {
        $count = 0;

        foreach ($this->cache->texyPostIds() as $postId) {
            $this->cache->forget($postId);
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
        return wp_texy_policy([
            'post_id' => $post->ID,
            'author_id' => (int) $post->post_author,
        ]);
    }

    /**
     * Obsah bez autora (komentáře, popisy termínů) se řídí guest profilem.
     */
    private function renderGuestContent(string $source): string
    {
        return $this->renderSafely(
            $source,
            wp_texy_policy(),
            $this->locale(),
            $this->settings->renderConfig(),
        );
    }

    private function renderer(): Renderer
    {
        return new Renderer(_wp_texy_syntax_registrars());
    }

    private function renderSafely(string $source, Policy $policy, string $locale, RenderConfig $config): string
    {
        try {
            return $this->renderer()->render($source, $policy, $locale, $config);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return Renderer::fallback($source);
        }
    }

    private function renderExcerptSafely(string $source, Policy $policy, string $locale, int $words, RenderConfig $config): string
    {
        try {
            return $this->renderer()->excerpt($source, $policy, $locale, $words, $config);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return Renderer::fallback($source);
        }
    }

    private function logRenderError(Throwable $error): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log(sprintf(
                'WP Texy!: render selhal (%s): %s',
                $error::class,
                $error->getMessage(),
            ));
        }
    }

    /**
     * Aplikuje odebraný wptexturize na netexy obsah.
     */
    private function applyRemovedTexturize(string $content): string
    {
        $removed = array_column($this->removedTypographyFilters, 'callback');

        if (!in_array('wptexturize', $removed, true) || !function_exists('wptexturize')) {
            return $content;
        }

        return wptexturize($content);
    }

    /**
     * Doplní odebraný wpautop na prioritě 10, tedy po případném aktivním
     * wptexturize. Obsah vykreslený přes Texy už odstavce má a wpautop
     * nedostane.
     */
    public function applyRemovedWpautop(string $content): string
    {
        $removed = array_column($this->removedTypographyFilters, 'callback');

        if (!in_array('wpautop', $removed, true) || !function_exists('wpautop')) {
            return $content;
        }

        if ($this->texyRendered) {
            return $content;
        }

        return wpautop($content);
    }

    private function requestMarksTexy(): bool
    {
        if (!isset($_POST['_wp_texy']) || $_POST['_wp_texy'] !== '1') {
            return false;
        }

        $postId = isset($_POST['post_ID']) && is_string($_POST['post_ID'])
            ? (int) $_POST['post_ID']
            : 0;

        // Nonce je vázaný na konkrétní příspěvek; bez ID jej nelze ověřit.
        if ($postId <= 0 || !current_user_can('edit_post', $postId)) {
            return false;
        }

        $post = get_post($postId);

        if (
            !$post instanceof \WP_Post
            || !in_array($post->post_type, $this->texyPostTypes(), true)
        ) {
            return false;
        }

        $nonce = isset($_POST['wp_texy_nonce']) && is_string($_POST['wp_texy_nonce'])
            ? $_POST['wp_texy_nonce']
            : '';

        return $nonce !== '' && wp_verify_nonce($nonce, 'wp_texy_save_' . $postId) !== false;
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
