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
 *   smí politiku autora jen zúžit (viz wp_texy_policy()) a při změně obsahu
 *   se zužuje i podle toho, kdo obsah ukládá, ne jen podle autora,
 * - Texy zdroj se zpracuje dřív než bloky a oEmbed (priorita 5) a jen tehdy,
 *   když filtr dostal obsah aktuálního příspěvku.
 */
final class Plugin
{
    public const POST_TYPES_FILTER = PostTypes::FILTER;

    public const VERSION_OPTION = 'wp_texy_version';

    /**
     * Nejdelší guest zdroj (komentář, popis termínu), který se renderuje.
     *
     * Guest obsah se nekešuje a nemá autora, který by za něj ručil;
     * bez limitu by jeden schválený patologický komentář stál při
     * každém zobrazení stránky sekundy CPU. Delší zdroj se vypíše
     * escapovaný jako text (fallback), stejně jako zdroj nad
     * Renderer::MAX_SOURCE_LENGTH.
     */
    public const MAX_GUEST_SOURCE_LENGTH = 16384;

    private static bool $booted = false;

    private static ?self $instance = null;

    private Settings $settings;

    private Cache $cache;

    /** @var array<int, list<string>> Stránky po filtru content_pagination pro jednotlivé příspěvky. */
    private array $paginationSnapshots = [];

    /** @var array<int, list<string>> Skutečné odkazy „pokračovat ve čtení“ pro jednotlivé příspěvky. */
    private array $moreLinkSnapshots = [];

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
        // Explicitní excerpt Texy příspěvku se nesmí dostat do embedu či
        // šablony jako surové HTML. Před wp_trim_excerpt ho proto sanitizujeme.
        add_filter('get_the_excerpt', [$this, 'filterExcerptForRead'], 9, 2);
        // Priorita 8: před make_clickable (9), které by jinak přepsalo zdroj komentáře.
        add_filter('comment_text', [$this, 'filterComment'], 8, 2);
        add_filter('term_description', [$this, 'filterTermDescription'], 9, 3);
        add_filter('use_block_editor_for_post_type', [$this, 'disableBlockEditor'], 10, 2);
        add_filter('user_can_richedit', [$this, 'disableRichEdit']);
        add_filter('wp_editor_settings', [$this, 'texyEditorSettings'], 10, 2);
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'saveMetaBox'], 10, 3);
        add_action('save_post', [$this, 'ensurePolicyOnSave'], 20);
        add_filter('rest_pre_dispatch', [$this, 'restDisableTypography'], 10, 3);
        // Zachytí skutečný výsledek WordPress transformací, aby kontrola původu
        // nemusela znovu spouštět cizí filtry.
        add_filter('content_pagination', [$this, 'rememberPagination'], PHP_INT_MAX, 2);
        add_filter('the_content_more_link', [$this, 'rememberMoreLink'], PHP_INT_MAX);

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

        try {
            return $this->filterContentChecked($content);
        } catch (Throwable $error) {
            // Politika, konfigurace, otisk ani cache I/O nesmí shodit
            // the_content na 500 ani propustit surové HTML. Fallback je
            // escapovaný zdroj; v archivu jen zkrácený výpis.
            $this->logRenderError($error);
            $this->texyRendered = true;

            return $this->isArchiveViewSafely()
                ? Renderer::excerptFallback($content, $this->excerptWordsSafely())
                : Renderer::fallback($content);
        }
    }

    private function filterContentChecked(string $content): string
    {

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
            // Neověřený obsah nesmí projít jako surové HTML: Texy zdroj mohl
            // při uložení obejít KSES. Necháme ho projít standardním post KSES.
            return $this->sanitizeUnverifiedContent($content);
        }

        $this->texyRendered = true;

        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $policy = $this->policyForPost($post);

        if ($this->isArchiveView()) {
            // Výpis se dělá ze zdroje příspěvku, ne z teaseru, který WordPress
            // už doplnil odkazem „pokračovat ve čtení“. Renderer z něj
            // renderuje jen ohraničený začátek a výsledek se kešuje.
            return $this->renderExcerptSafely(
                $post->ID,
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
        $cached = $this->cacheGet($post->ID, $fingerprint);

        if ($cached !== null) {
            return $cached;
        }

        $html = $this->tryRender($source, $policy, $locale, $config);

        if ($html === null) {
            // Chybový fallback se nekešuje jako úspěch: přechodná chyba
            // nesmí pro daný otisk zůstat natrvalo.
            return Renderer::fallback($source);
        }

        $this->cachePut($post->ID, $fingerprint, $html);

        return $html;
    }

    /**
     * Zapamatuje stránky přesně tak, jak je vrátil filtr content_pagination.
     */
    public function rememberPagination(mixed $pages, mixed $post = null): mixed
    {
        if (!$post instanceof \WP_Post || !is_array($pages)) {
            return $pages;
        }

        $clean = [];

        foreach ($pages as $page) {
            if (is_string($page)) {
                $clean[] = $page;
            }
        }

        if ($clean !== []) {
            $this->paginationSnapshots[$post->ID] = $clean;
        }

        return $pages;
    }

    /**
     * Zapamatuje finální podobu odkazu „pokračovat ve čtení“.
     */
    public function rememberMoreLink(string $link): string
    {
        $postId = 0;

        if (preg_match('~#more-(\d+)~', $link, $matches) === 1) {
            $postId = (int) $matches[1];
        } else {
            $post = get_post();

            if ($post instanceof \WP_Post) {
                $postId = $post->ID;
            }
        }

        if ($postId > 0) {
            if (!isset($this->moreLinkSnapshots[$postId])) {
                $this->moreLinkSnapshots[$postId] = [];
            }

            if (!in_array($link, $this->moreLinkSnapshots[$postId], true)) {
                $this->moreLinkSnapshots[$postId][] = $link;
            }
        }

        return $link;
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
     * Ověřuje se jen řetězec, který může vzniknout z uloženého zdroje. Známé
     * transformace WordPressu (content_pagination, more/nextpage včetně blokových
     * značek, force_balance_tags, výňatkový pipeline) se porovnávají přímo.
     * Neznámý obsah se do Texy nepředá a filterContent() ho sanitizuje.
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

        return $this->matchesArchiveContent($candidate, $post);
    }

    /**
     * Archivní obsah může obsahovat vygenerovaný odkaz „pokračovat ve čtení“
     * a být kvůli neuzavřeným značkám přeformátovaný přes force_balance_tags().
     * Porovnává se buď přesně s uloženým finálním odkazem, nebo se odkaz
     * bezpečně oddělí a zbytek se porovná se známým teaserem.
     */
    private function matchesArchiveContent(string $candidate, \WP_Post $post): bool
    {
        foreach ($this->expectedArchiveSegments($post) as $segment) {
            if ($candidate === $segment) {
                return true;
            }
        }

        $teaser = $this->withoutTrailingMoreLink($candidate, $post->ID);

        return $teaser !== null && $this->isExpectedSegment($teaser, $post);
    }

    /**
     * Je $candidate shodný s jedním z tvarů, které WordPress umí vyrobit ze zdroje?
     */
    private function isExpectedSegment(string $candidate, \WP_Post $post): bool
    {
        foreach ($this->expectedSegments($post->post_content, $post) as $segment) {
            if ($candidate === $segment) {
                return true;
            }
        }

        return false;
    }

    /**
     * Teaser bez odkazu „pokračovat ve čtení“, nebo null.
     *
     * Používá se jen k rozhodnutí, jestli jde o obsah příspěvku, nikdy
     * k přípravě textu pro Texy. Odkazem může být i obalený odkaz s dalšími
     * atributy; samotný odkaz se nikdy nevykresluje.
     */
    private function withoutTrailingMoreLink(string $content, int $postId): ?string
    {
        $pattern = '~^(.*?)\s*<a\b[^>]*\bhref="[^"]*#more-' . $postId . '"[^>]*>.*?</a>(?:\s|</[a-z][^>]*>)*$~is';

        if (preg_match($pattern, $content, $matches) !== 1) {
            return null;
        }

        return trim($matches[1]);
    }

    /**
     * Texty, které smí WordPress předat filtru the_content pro daný zdroj.
     * Všechny jsou ořezané, stejně jako porovnávaný obsah.
     *
     * @return list<string>
     */
    private function expectedSegments(string $source, \WP_Post $post): array
    {
        $anchor = '<span id="more-' . $post->ID . '"></span>';

        $segments = [$source]; // REST předává celý zdroj

        foreach ($this->expectedPages($source, $post) as $page) {
            $segments[] = $page;

            foreach ($this->morePageVariants($page) as $pageVariant) {
                $more = $this->splitMore($pageVariant);

                if ($more === null) {
                    continue;
                }

                [$teaser, $rest] = $more;

                $segments[] = $teaser;
                $segments[] = $teaser . $anchor . $rest;     // detail
                $segments[] = $anchor . $rest;                // <!--noteaser-->
                $segments[] = $this->balanceTags($teaser);   // archiv bez odkazu (wp_trim_excerpt)
            }
        }

        return $this->normalizeSegments($this->withExcerptVariants($segments));
    }

    /**
     * Archivní varianty s finálním odkazem „pokračovat ve čtení“.
     *
     * Odkaz se nezískává zpětným voláním filtrů, ale zachycením jejich
     * skutečného výsledku. Tím se respektuje i vlastní markup tématu.
     *
     * @return list<string>
     */
    private function expectedArchiveSegments(\WP_Post $post): array
    {
        $links = $this->moreLinkSnapshots[$post->ID] ?? [];

        if ($links === []) {
            return [];
        }

        $segments = [];

        foreach ($this->expectedPages($post->post_content, $post) as $page) {
            foreach ($this->morePageVariants($page) as $pageVariant) {
                $more = $this->splitMore($pageVariant);

                if ($more === null) {
                    continue;
                }

                $teaser = $more[0];

                foreach ($links as $link) {
                    $segments[] = $this->balanceTags($teaser . $link);
                }
            }
        }

        return $this->normalizeSegments($segments);
    }

    /**
     * Stránky po stejné normalizaci, jakou dělá WP_Query::generate_postdata(),
     * včetně skutečného výsledku filtru content_pagination.
     *
     * @return list<string>
     */
    private function expectedPages(string $source, \WP_Post $post): array
    {
        $pages = [$source];

        if (str_contains($source, '<!--nextpage-->')) {
            $content = str_replace(
                ["\n<!--nextpage-->\n", "\n<!--nextpage-->", "<!--nextpage-->\n"],
                '<!--nextpage-->',
                $source,
            );
            $content = str_replace(
                ['<!-- wp:nextpage -->', '<!-- /wp:nextpage -->'],
                '',
                $content,
            );

            if (str_starts_with($content, '<!--nextpage-->')) {
                $content = substr($content, 15);
            }

            $pages = explode('<!--nextpage-->', $content);
        }

        $clean = [];

        foreach ($pages as $page) {
            $clean[] = $page;
        }

        foreach ($this->paginationSnapshots[$post->ID] ?? [] as $page) {
            $clean[] = $page;
        }

        return $clean;
    }

    /**
     * Varianty stránky s blokovými značkami core/more a bez nich.
     * WordPress je odstraní jen v některých případech, proto se berou obě.
     *
     * @return list<string>
     */
    private function morePageVariants(string $page): array
    {
        $variants = [$page];
        $withoutBlocks = preg_replace('/<!-- \/?wp:more(.*?) -->/', '', $page);

        if (is_string($withoutBlocks) && $withoutBlocks !== $page) {
            $variants[] = $withoutBlocks;
        }

        return $variants;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function splitMore(string $page): ?array
    {
        if (preg_match('/<!--more(.*?)?-->/', $page, $matches) !== 1) {
            return null;
        }

        $parts = explode($matches[0], $page, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    private function balanceTags(string $value): string
    {
        return function_exists('force_balance_tags') ? force_balance_tags($value) : $value;
    }

    /**
     * Varianty výňatkového pipeline: strip_shortcodes() → excerpt_remove_blocks()
     * → excerpt_remove_footnotes().
     *
     * @param list<string> $segments
     * @return list<string>
     */
    private function withExcerptVariants(array $segments): array
    {
        $variants = [];

        foreach ($segments as $segment) {
            $variants[] = $segment;

            if (!function_exists('strip_shortcodes')) {
                continue;
            }

            $current = strip_shortcodes($segment);
            $variants[] = $current;

            if (function_exists('excerpt_remove_blocks')) {
                $current = excerpt_remove_blocks($current);
                $variants[] = $current;

                if (function_exists('excerpt_remove_footnotes')) {
                    $variants[] = excerpt_remove_footnotes($current);
                }
            }
        }

        return $variants;
    }

    /**
     * @param list<string> $segments
     * @return list<string>
     */
    private function normalizeSegments(array $segments): array
    {
        $trimmed = [];

        foreach ($segments as $segment) {
            $segment = trim($segment);

            if ($segment !== '') {
                $trimmed[] = $segment;
            }
        }

        return array_values(array_unique($trimmed));
    }

    /**
     * Neověřený obsah se nesmí vypsat jako surové HTML: Texy zdroj mohl
     * projít uložením bez KSES. Projde proto standardním post KSES.
     */
    private function sanitizeUnverifiedContent(string $content): string
    {
        if (function_exists('wp_kses_post')) {
            return wp_kses_post($content);
        }

        return Renderer::fallback($content);
    }

    /**
     * Explicitní výpis může být také Texy zdroj; převede se na text.
     */
    public function filterExcerpt(string $excerpt): string
    {
        try {
            return $this->filterExcerptChecked($excerpt);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return Renderer::excerptFallback($excerpt, $this->excerptWordsSafely());
        }
    }

    private function filterExcerptChecked(string $excerpt): string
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
            $post->ID,
            $source,
            $this->policyForPost($post),
            $this->locale(),
            (int) $this->settings->get('excerpt_words'),
            $this->settings->renderConfig(),
        );
    }

    /**
     * Explicitní excerpt Texy příspěvku je Texy zdroj, ale čte se přes
     * `get_the_excerpt()` i pro WordPress embed, REST a témata. Do těchto
     * cest nesmí uniknout surové HTML; před `wp_trim_excerpt` ho proto
     * sanitizujeme standardním post KSES. Běžný `the_excerpt` jej potom
     * bezpečně převede na text.
     *
     * @param mixed $post
     */
    public function filterExcerptForRead(string $excerpt, mixed $post = null): string
    {
        try {
            return $this->filterExcerptForReadChecked($excerpt, $post);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return Renderer::excerptFallback($excerpt, $this->excerptWordsSafely());
        }
    }

    private function filterExcerptForReadChecked(string $excerpt, mixed $post = null): string
    {
        $post = get_post($post);

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return $excerpt;
        }

        if (post_password_required($post)) {
            return $excerpt;
        }

        if (trim($excerpt) === '') {
            return $excerpt;
        }

        return $this->sanitizeUnverifiedContent($excerpt);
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
        try {
            if ($this->settings->get('comments') !== true) {
                return $commentText;
            }

            return $this->renderGuestContent($commentText);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return Renderer::fallback($commentText);
        }
    }

    /**
     * Popisy kategorií a štítků jsou také veřejný obsah, proto guest profil.
     */
    public function filterTermDescription(string $description, int $termId = 0, string $taxonomy = ''): string
    {
        try {
            if ($this->settings->get('terms') !== true) {
                return $description;
            }

            return $this->renderGuestContent($description);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return Renderer::fallback($description);
        }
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
     * KSES by ořezal HTML uvnitř Texy zdroje v post_content (ukázky kódu).
     * Obchází se jen pro content_save_pre v požadavku s platným nonce, který
     * ukládá Texy zdroj. Excerpt zůstává pod KSES; čte se přes get_the_excerpt
     * (embed, REST, šablony), a proto se nesmí ukládat jako surové HTML.
     */
    public function maybeDisableKses(): void
    {
        if (!$this->requestMarksTexy()) {
            return;
        }

        remove_filter('content_save_pre', 'wp_filter_post_kses');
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
     * Uložení příspěvku (hook save_post): snapshot se smí přepočítat
     * podle ukládajícího, pokud se změnil obsah.
     */
    public function ensurePolicyOnSave(int $postId): void
    {
        $this->ensurePolicy($postId, true);
    }

    /**
     * Vyhodnotí politiku příspěvku, uloží snapshot a zahřeje cache.
     *
     * Pravidla pro snapshot:
     * - Změnil-li se obsah při uložení a ukládající je známý, snapshot je
     *   průnik politiky autora a politiky ukládajícího. Editor bez
     *   `unfiltered_html` tak nemůže do trusted příspěvku uložit script,
     *   který by se vykreslil podle práv autora.
     * - Bez změny obsahu (rebuild cache, úprava metadat, bulk edit) se
     *   užší snapshot zachovává; nikdy se sám nerozšíří na aktuální
     *   politiku autora. Povýšení autora proto neoživí dříve escapovaný
     *   obsah, dokud autor sám obsah nezmění a neuloží.
     * - Programatické uložení bez aktuálního uživatele politiku nerozšíří.
     * - Starší příspěvky bez otisku obsahu se při prvním uložení zužují
     *   i podle ukládajícího, při rebuildu se snapshot jen zachová.
     */
    /**
     * Vrací true, když je po volání v cache platné HTML celého obsahu
     * (zahřáté teď, nebo už tam bylo). Rebuild podle toho počítá jen
     * skutečně přebudované příspěvky.
     *
     * Výjimka odsud nikdy nepropadne: uložení příspěvku nesmí spadnout
     * kvůli politice ani cache. Když se užší snapshot nepodaří uložit,
     * pokusí se uložit nejpřísnější politiku a zahodit cache, aby starší
     * širší snapshot nezůstal v platnosti (fail closed).
     */
    public function ensurePolicy(int $postId, bool $fromSave = false): bool
    {
        $snapshotStored = false;

        try {
            return $this->ensurePolicyChecked($postId, $fromSave, $snapshotStored);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            if (!$snapshotStored) {
                try {
                    PolicyStore::store($postId, _wp_texy_fail_closed_policy());
                } catch (Throwable) {
                    // Ani nouzový zápis neprošel; víc v téhle situaci udělat nejde.
                }
            }

            try {
                $this->cache->forget($postId);
            } catch (Throwable) {
            }

            return false;
        }
    }

    private function ensurePolicyChecked(int $postId, bool $fromSave, bool &$snapshotStored): bool
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return false;
        }

        if (wp_is_post_autosave($postId) !== false || wp_is_post_revision($postId) !== false) {
            return false;
        }

        if (!PostMeta::isTexy($postId)) {
            return false;
        }

        $post = get_post($postId);

        if (!$post instanceof \WP_Post) {
            return false;
        }

        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $source = $post->post_content;

        $authorPolicy = wp_texy_policy(['author_id' => (int) $post->post_author]);
        $stored = PolicyStore::forPost($postId);
        $contentHash = PolicyStore::contentHash($post->post_content, $post->post_excerpt);
        $storedHash = PolicyStore::hashForPost($postId);
        $contentChanged = $storedHash !== null && !hash_equals($storedHash, $contentHash);
        $saverId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        if ($fromSave && $saverId > 0 && ($stored === null || $contentChanged)) {
            // Nový příspěvek nebo skutečná změna obsahu: rozhoduje užší
            // z práv autora a práv toho, kdo obsah právě ukládá.
            $snapshot = $authorPolicy->intersect($this->saverPolicy($post, $saverId));
        } elseif ($stored !== null) {
            // Obsah se nezměnil (nebo ukládá program bez uživatele):
            // snapshot se zachová, jen se ořízne na aktuální práva autora
            // a aktuální definici svého profilu. Při prvním uložení staršího
            // příspěvku bez otisku se navíc zužuje podle ukládajícího.
            $snapshot = _wp_texy_resolve_snapshot($stored, $authorPolicy);

            if ($fromSave && $saverId > 0 && $storedHash === null) {
                $snapshot = $snapshot->intersect($this->saverPolicy($post, $saverId));
            }
        } else {
            $snapshot = $authorPolicy;
        }

        if ($stored === null || $stored->fingerprint() !== $snapshot->fingerprint()) {
            if (!PolicyStore::store($postId, $snapshot)) {
                // Zápis selhal bez výjimky: starší (možná širší) snapshot
                // nesmí zůstat v platnosti. Nouzově nejpřísnější politika;
                // když ani ta nejde uložit, aspoň se zahodí cache a otisk
                // obsahu se neposune, takže další uložení zkusí znovu.
                if (!PolicyStore::store($postId, _wp_texy_fail_closed_policy())) {
                    $this->cache->forget($postId);

                    return false;
                }
            }
        }

        if ($storedHash !== $contentHash) {
            PolicyStore::storeHash($postId, $contentHash);
        }

        // Odteď už chyba nesmí snapshot přepsat nouzovou politikou:
        // uložený snapshot je platný, selhat může jen zahřívání cache.
        $snapshotStored = true;

        // Cache se zahřívá podle politiky, kterou skutečně použije render.
        $policy = $this->policyForPost($post);

        if (!_wp_texy_syntax_cache_usable()) {
            // Stará cache by mohla být z jiné verze syntaxí; nikdy ji nepoužij.
            $this->cache->forget($postId);

            return false;
        }

        $fingerprint = $this->cache->fingerprint(
            $source,
            $policy,
            $locale,
            $config,
            _wp_texy_syntax_fingerprint(),
        );

        if ($this->cacheGet($postId, $fingerprint) !== null) {
            return true;
        }

        // Cache se doplní i tehdy, když se politika nezměnila. Bez toho by
        // `wp texy cache rebuild` po flushi nic nepřegeneroval. Chybový
        // fallback se ale nekešuje a příspěvek se nepočítá jako přebudovaný.
        $html = $this->tryRender($source, $policy, $locale, $config);

        if ($html === null) {
            return false;
        }

        return $this->cachePut($postId, $fingerprint, $html);
    }

    /**
     * Přebuduje cache všech Texy příspěvků.
     *
     * Vrací počet příspěvků, pro které je po rebuildu v cache platné HTML
     * celého obsahu. Příspěvky, jejichž render selhal (fallback se
     * nekešuje), se nepočítají — hlášení nesmí tvrdit opak.
     */
    public function rebuildCache(): int
    {
        $count = 0;

        foreach ($this->cache->texyPostIds() as $postId) {
            try {
                $this->cache->forget($postId);
            } catch (Throwable $error) {
                $this->logRenderError($error);
                continue;
            }

            if ($this->ensurePolicy($postId)) {
                $count++;
            }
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
     * Politika uživatele, který obsah právě ukládá.
     *
     * Filtr `wp_texy_policy` ji smí jen zúžit, stejně jako politiku autora;
     * v kontextu dostane i `saver_id`, aby poznal, čí politiku zužuje.
     */
    private function saverPolicy(\WP_Post $post, int $saverId): Policy
    {
        return _wp_texy_apply_policy_filter(Profiles::forUser($saverId), [
            'author_id' => (int) $post->post_author,
            'post_id' => $post->ID,
            'saver_id' => $saverId,
        ]);
    }

    /**
     * Obsah bez autora (komentáře, popisy termínů) se řídí guest profilem.
     */
    private function renderGuestContent(string $source): string
    {
        if (strlen($source) > self::MAX_GUEST_SOURCE_LENGTH) {
            return Renderer::fallback($source);
        }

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
        return $this->tryRender($source, $policy, $locale, $config)
            ?? Renderer::fallback($source);
    }

    /**
     * Render, který při chybě vrací null místo fallbacku.
     *
     * Volající, kteří výsledek kešují, tak poznají úspěch od chyby
     * a chybový fallback nikdy neuloží jako platné HTML.
     */
    private function tryRender(string $source, Policy $policy, string $locale, RenderConfig $config): ?string
    {
        try {
            return $this->renderer()->render($source, $policy, $locale, $config);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return null;
        }
    }

    /**
     * Excerpt se kešuje ve stejném záznamu jako plné HTML, jen s vlastní
     * variantou otisku (včetně počtu slov). Bez cache by každý anonymní
     * request na archiv znovu renderoval začátek zdroje; chybový
     * fallback se jako úspěch nekešuje, stejně jako u plného obsahu.
     */
    private function renderExcerptSafely(
        int $postId,
        string $source,
        Policy $policy,
        string $locale,
        int $words,
        RenderConfig $config,
    ): string {
        $fingerprint = null;

        try {
            if (_wp_texy_syntax_cache_usable()) {
                $fingerprint = $this->cache->fingerprint(
                    $source,
                    $policy,
                    $locale,
                    $config,
                    _wp_texy_syntax_fingerprint(),
                    'excerpt:' . $words,
                );
                $cached = $this->cacheGet($postId, $fingerprint);

                if ($cached !== null) {
                    return $cached;
                }
            }

            $html = $this->renderer()->excerpt($source, $policy, $locale, $words, $config);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            // Výpis nikdy nevypisuje celý zdroj, ani při chybě.
            return Renderer::excerptFallback($source, $words);
        }

        if ($fingerprint !== null) {
            $this->cachePut($postId, $fingerprint, $html);
        }

        return $html;
    }

    /**
     * Čtení cache nesmí shodit výstup; chyba znamená prostě cache miss.
     */
    private function cacheGet(int $postId, string $fingerprint): ?string
    {
        try {
            return $this->cache->get($postId, $fingerprint);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return null;
        }
    }

    /**
     * Zápis cache nesmí shodit výstup ani zahodit úspěšně vyrenderované
     * HTML. Vrací, jestli je záznam skutečně uložený.
     */
    private function cachePut(int $postId, string $fingerprint, string $html): bool
    {
        try {
            $this->cache->put($postId, $fingerprint, $html);

            return $this->cache->get($postId, $fingerprint) !== null;
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return false;
        }
    }

    private function isArchiveViewSafely(): bool
    {
        try {
            return $this->isArchiveView();
        } catch (Throwable) {
            return false;
        }
    }

    private function excerptWordsSafely(): int
    {
        try {
            return (int) $this->settings->get('excerpt_words');
        } catch (Throwable) {
            return Renderer::EXCERPT_WORDS;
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
