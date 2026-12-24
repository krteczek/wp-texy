<?php

declare(strict_types=1);

namespace WpTexy;

use Throwable;
use WpTexy\Admin\SettingsPage;

defined('ABSPATH') || exit;

/**
 * Entry point of the WP Texy! plugin.
 *
 * Holds the WordPress integration: content filters, the Texy flag, disabling
 * editors, the metabox, policy storage and the cache.
 *
 * Rules:
 * - full rendering only on the single post view; archives get a text excerpt
 *   without raw Texy syntax (full archive rendering will come with the cache),
 * - KSES is bypassed only for a request that saves a flagged Texy source,
 * - the policy is stored with the post as a snapshot and rendering only reads
 *   it; the snapshot may only narrow the author's policy (see wp_texy_policy())
 *   and, when the content changes, it is narrowed by who saves the content
 *   too, not just by the author,
 * - the Texy source is processed before blocks and oEmbed (priority 5) and
 *   only when the filter received the current post's content.
 */
final class Plugin
{
    public const POST_TYPES_FILTER = PostTypes::FILTER;

    public const VERSION_OPTION = 'wp_texy_version';

    /**
     * Longest guest source (comment, term description) that gets rendered.
     *
     * Guest content is not cached and has no author to vouch for it;
     * without a limit, one approved pathological comment would cost
     * seconds of CPU on every page view. A longer source is output
     * escaped as text (fallback), just like a source over
     * Renderer::MAX_SOURCE_LENGTH.
     */
    public const MAX_GUEST_SOURCE_LENGTH = 16384;

    private static bool $booted = false;

    private static ?self $instance = null;

    private Settings $settings;

    private Cache $cache;

    private SourceHashIndex $sourceHashes;

    /** @var array<int, list<string>> Pages after the content_pagination filter, per post. */
    private array $paginationSnapshots = [];

    /** @var array<int, list<string>> Actual “continue reading” links, per post. */
    private array $moreLinkSnapshots = [];

    /** @var list<array{hook: string, callback: string, priority: int}> */
    private array $removedTypographyFilters = [];

    /** @var list<array{hook: string, callback: string, priority: int}> */
    private array $removedExtraTypographyFilters = [];

    /** @var list<array{key: int|string, original: mixed, wrapper: string, priority: int}> */
    private array $replacedExcerptFilters = [];

    /**
     * Did the last the_content call render the content through Texy?
     * Determines whether the removed typography filters should be applied
     * to it manually.
     */
    private bool $texyRendered = false;

    /** Post ID whose save request verified the Texy nonce (KSES bypass scope). */
    private int $ksesBypassPostId = 0;

    private function __construct()
    {
        $this->settings = new Settings();
        $this->cache = new Cache();
        $this->sourceHashes = new SourceHashIndex();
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
     * Plugin instance (for the CLI and downstream plugins).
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
        // Priority 5: before do_blocks (9) and oEmbed (8), which would
        // otherwise work on the source in Texy syntax.
        add_filter('the_content', [$this, 'filterContent'], 5);
        // Typography for other content stays where the original wptexturize did it.
        add_filter('the_content', [$this, 'texturizeOtherContent'], 9);
        add_filter('the_excerpt', [$this, 'filterExcerpt'], 9);
        add_filter('the_excerpt_rss', [$this, 'filterExcerptRss'], 9);
        // An explicit excerpt of a Texy post must not reach an embed or a
        // template as raw HTML. We therefore sanitize it before wp_trim_excerpt.
        add_filter('get_the_excerpt', [$this, 'filterExcerptForRead'], 9, 2);
        // Priority 8: before make_clickable (9), which would otherwise rewrite the comment source.
        add_filter('comment_text', [$this, 'filterComment'], 8, 2);
        add_filter('term_description', [$this, 'filterTermDescription'], 9, 3);
        add_filter('use_block_editor_for_post_type', [$this, 'disableBlockEditor'], 10, 2);
        add_filter('user_can_richedit', [$this, 'disableRichEdit']);
        add_filter('wp_editor_settings', [$this, 'texyEditorSettings'], 10, 2);
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'saveMetaBox'], 10, 3);
        add_action('save_post', [$this, 'ensurePolicyOnSave'], 20);
        // After the metabox (flag) and policy handling: keeps the source
        // hash index in line with content changes and unflagging.
        add_action('save_post', [$this, 'syncSourceHashIndex'], 30);
        add_action('deleted_post', [$this, 'forgetSourceHashIndex']);
        add_filter('rest_pre_dispatch', [$this, 'restDisableTypography'], 10, 3);
        // Captures the actual result of WordPress transformations so the
        // origin check does not have to re-run foreign filters.
        // Spike post_content_filtered: source lives in the filtered field,
        // safe HTML in post_content. Revisions must carry the source too.
        add_filter('_wp_post_revision_fields', [$this, 'revisionFields']);
        add_filter('the_editor_content', [$this, 'editorContent']);
        foreach ($this->texyPostTypes() as $postType) {
            add_filter('rest_prepare_' . $postType, [$this, 'restPrepare'], 10, 2);
        }
        add_filter('content_pagination', [$this, 'rememberPagination'], PHP_INT_MAX, 2);
        add_filter('the_content_more_link', [$this, 'rememberMoreLink'], PHP_INT_MAX);

        if (is_admin()) {
            (new SettingsPage($this, $this->settings, $this->cache))->register();
            add_action('admin_notices', [$this, 'deactivationWarningNotice']);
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
     * Invalidates the cache after a plugin upgrade (engine or output template change).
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
     * Texy post types from the settings, extendable via a filter.
     *
     * @return list<string>
     */
    public function texyPostTypes(): array
    {
        return PostTypes::effective($this->settings);
    }

    /**
     * Full HTML only on the single view; archives get a text excerpt.
     *
     * Runs at priority 5, i.e. before `do_blocks` and oEmbed. Processes only
     * the current post's content: the_content is also called with foreign
     * strings (widgets, related posts, shortcode content) and those must not
     * be rendered as Texy. texturizeOtherContent() adds typography for the
     * other content.
     */
    public function filterContent(string $content): string
    {
        // The flag applies to a single the_content filter call only.
        $this->texyRendered = false;

        try {
            return $this->filterContentChecked($content);
        } catch (Throwable $error) {
            // Policy, configuration, fingerprint and cache I/O must not crash
            // the_content into a 500 or let raw HTML through. The fallback is
            // the escaped source; in archives just a shortened excerpt.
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
            // Another plugin may pass a Texy post's stored source through
            // the_content without setup_postdata(), so the global post is
            // not that post. The source bypassed KSES on save and must not
            // leave as raw HTML. Only an exact match with a flagged post's
            // stored source is sanitized; genuinely foreign content (widgets,
            // blocks of a non-Texy post) stays untouched.
            return $this->isFlaggedTexySource($content)
                ? $this->sanitizeUnverifiedContent($content)
                : $content;
        }

        // For a password-protected post WordPress sends the form to the
        // filter, never the source. It must not be overwritten by rendering,
        // or the content would leak.
        if (post_password_required($post)) {
            return $content;
        }

        $filteredSource = $post->post_content_filtered;

        if ($filteredSource !== '') {
            // Spike: render from the source in post_content_filtered;
            // $content is already safe HTML. Segment (more/nextpage)
            // handling is not proven by the spike yet.
            $content = $filteredSource;
        } elseif (!$this->matchesPostSource($content, $post)) {
            // Unverified content must not pass as raw HTML: the Texy source
            // may have bypassed KSES when saved. Let it go through the
            // standard post KSES.
            return $this->sanitizeUnverifiedContent($content);
        }

        $this->texyRendered = true;

        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $policy = $this->policyForPost($post);

        if ($this->isArchiveView()) {
            // The excerpt is made from the post source, not from the teaser
            // WordPress already extended with a “continue reading” link. The
            // renderer renders only a bounded beginning of it and the result
            // is cached.
            return $this->renderExcerptSafely(
                $post->ID,
                $this->archiveSource($post),
                $policy,
                $locale,
                (int) $this->settings->get('excerpt_words'),
                $config,
            );
        }

        // `$content` has already been split on <!--more--> and <!--nextpage-->.
        // Rendering `$post->post_content` would discard both.
        $source = $content;

        if (!_wp_texy_syntax_cache_usable()) {
            // Without a custom syntax version the cache must not be used.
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
            // The error fallback is not cached as a success: a transient error
            // must not stick permanently for this fingerprint.
            return Renderer::fallback($source);
        }

        $this->cachePut($post->ID, $fingerprint, $html);

        return $html;
    }

    /**
     * Remembers the pages exactly as the content_pagination filter returned them.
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
     * Remembers the final form of the “continue reading” link.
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
     * Source for the archive excerpt: shortcodes are removed from it so
     * their markup does not appear in the excerpt as text.
     */
    private function archiveSource(\WP_Post $post): string
    {
        $source = $post->post_content_filtered !== ''
            ? $post->post_content_filtered
            : $post->post_content;

        return function_exists('strip_shortcodes')
            ? strip_shortcodes($source)
            : $source;
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    public function revisionFields(array $fields): array
    {
        $fields['post_content_filtered'] = __('Texy source', 'wp-texy');

        return $fields;
    }

    public function editorContent(string $content): string
    {
        $post = get_post();

        if (
            $post instanceof \WP_Post
            && PostMeta::isTexy($post->ID)
            && $post->post_content_filtered !== ''
        ) {
            return $post->post_content_filtered;
        }

        return $content;
    }

    /** Spike: REST content.raw stays safe HTML, source is its own field. */
    public function restPrepare(mixed $response, mixed $post = null): mixed
    {
        if (
            is_object($response)
            && isset($response->data)
            && is_array($response->data)
            && $post instanceof \WP_Post
            && PostMeta::isTexy($post->ID)
        ) {
            $response->data['texy_source'] = $post->post_content_filtered;
        }

        return $response;
    }

    /**
     * Applies wptexturize to content that did not go through Texy, even if
     * the filter was removed for this page. Runs at priority 9, i.e. after
     * do_blocks, just like before.
     */
    public function texturizeOtherContent(string $content): string
    {
        if ($this->texyRendered) {
            return $content;
        }

        return $this->applyRemovedTexturize($content);
    }

    /**
     * Is $content exactly the text WordPress produced from this post's source?
     *
     * Only a string that can arise from the stored source is verified. Known
     * WordPress transformations (content_pagination, more/nextpage including
     * block markers, force_balance_tags, the excerpt pipeline) are compared
     * directly. Unknown content is not handed to Texy and filterContent()
     * sanitizes it.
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
     * Archive content may contain the generated “continue reading” link and
     * may be reformatted by force_balance_tags() because of unclosed tags.
     * It is either compared exactly against the stored final link, or the
     * link is separated safely and the rest compared with the known teaser.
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
     * Does $candidate match one of the shapes WordPress can produce from the source?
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
     * The teaser without the “continue reading” link, or null.
     *
     * Used only to decide whether this is the post's content, never to
     * prepare text for Texy. The link may also be a wrapped link with extra
     * attributes; the link itself is never rendered.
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
     * Texts WordPress may pass to the the_content filter for this source.
     * All are trimmed, just like the compared content.
     *
     * @return list<string>
     */
    private function expectedSegments(string $source, \WP_Post $post): array
    {
        $anchor = '<span id="more-' . $post->ID . '"></span>';

        $segments = [$source]; // REST passes the whole source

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
                $segments[] = $this->balanceTags($teaser);   // archive without the link (wp_trim_excerpt)
            }
        }

        return $this->normalizeSegments($this->withExcerptVariants($segments));
    }

    /**
     * Archive variants with the final “continue reading” link.
     *
     * The link is not obtained by calling the filters again, but by capturing
     * their actual result. That also respects the theme's own markup.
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
     * Pages after the same normalization WP_Query::generate_postdata() does,
     * including the actual result of the content_pagination filter.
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
     * Page variants with and without the core/more block markers.
     * WordPress removes them only in some cases, so both are taken.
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
     * Excerpt pipeline variants: strip_shortcodes() → excerpt_remove_blocks()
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
     * Unverified content must not be output as raw HTML: the Texy source
     * may have been saved without KSES. It therefore goes through the
     * standard post KSES.
     */
    private function sanitizeUnverifiedContent(string $content): string
    {
        if (function_exists('wp_kses_post')) {
            return wp_kses_post($content);
        }

        return Renderer::fallback($content);
    }

    /**
     * Is $content exactly the stored source of some flagged Texy post?
     *
     * Used only when the global post is not a Texy post (foreign
     * the_content call without setup_postdata()). Segments produced by
     * <!--more-->/<!--nextpage--> splitting are not matched here — without
     * the post identity they cannot be told apart from foreign HTML, so
     * callers must setup_postdata() for those; the full stored source,
     * which is what a related-posts plugin passes, is covered. Content
     * without markup cannot carry raw HTML and skips the lookup.
     */
    private function isFlaggedTexySource(string $content): bool
    {
        if (!str_contains($content, '<')) {
            return false;
        }

        // Hash comparison against the maintained index; comparing the
        // candidate with every flagged post's post_content was an
        // unindexed LONGTEXT scan on every foreign the_content call.
        return $this->sourceHashes->contains($content);
    }

    public function syncSourceHashIndex(int $postId): void
    {
        try {
            $this->sourceHashes->sync($postId);
        } catch (Throwable $error) {
            // Saving a post must not fail because of the index; a missing
            // entry only narrows the foreign-source guard until the next
            // save or rebuild.
            $this->logRenderError($error);
        }
    }

    public function forgetSourceHashIndex(int $postId): void
    {
        try {
            $this->sourceHashes->forget($postId);
        } catch (Throwable $error) {
            $this->logRenderError($error);
        }
    }

    /**
     * Warns on the Plugins screen — the last place the admin sees before
     * deactivating. A notice after deactivation cannot work: the plugin's
     * code no longer runs, so a deactivation hook plus transient would
     * never be rendered. The warning therefore shows while the plugin is
     * still active, only where deactivation happens, and only when
     * flagged posts actually exist.
     */
    public function deactivationWarningNotice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!is_object($screen) || !isset($screen->id)
            || !in_array($screen->id, ['plugins', 'plugins-network'], true)
        ) {
            return;
        }

        $flagged = get_posts([
            'post_type' => 'any',
            'post_status' => 'any',
            'numberposts' => 1,
            'fields' => 'ids',
            'meta_key' => PostMeta::FLAG,
            'meta_value' => '1',
        ]);

        if ($flagged === []) {
            return;
        }

        $guide = sprintf(
            '<a href="%s">docs/deactivation-guard.md</a>',
            esc_url(plugins_url('docs/deactivation-guard.md', WP_TEXY_FILE)),
        );

        printf(
            '<div class="notice notice-warning"><p>%s</p></div>',
            sprintf(
                esc_html__(
                    'WP Texy! posts store Texy source that may contain HTML saved bypassing KSES. Before deactivating WP Texy!, convert or sanitize those posts, or install the must-use guard described in %s; otherwise WordPress will print the source as raw HTML.',
                    'wp-texy',
                ),
                $guide,
            ),
        );
    }

    private function isPreview(): bool
    {
        return function_exists('is_preview') && is_preview();
    }

    /**
     * An explicit excerpt may also be a Texy source; it is converted to text.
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
     * The explicit excerpt of a Texy post is a Texy source, but it is also
     * read via `get_the_excerpt()` for WordPress embeds, REST and themes.
     * Raw HTML must not leak into those paths; before `wp_trim_excerpt` we
     * therefore sanitize it with the standard post KSES. The regular
     * `the_excerpt` then safely converts it to text.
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
     * The RSS excerpt behaves the same as `the_excerpt`.
     */
    public function filterExcerptRss(string $excerpt): string
    {
        return $this->filterExcerpt($excerpt);
    }

    /**
     * Comments are visitor content, hence the guest profile.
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
     * Term descriptions of every taxonomy are public content too, hence the guest profile.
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
     * Other Texy outputs must not go through WordPress typography twice.
     */
    public function disableExtraTypographyFilters(bool $force = false): void
    {
        if (!$force && ($this->removedExtraTypographyFilters !== [] || $this->replacedExcerptFilters !== [])) {
            return;
        }

        if ($this->settings->get('comments') === true) {
            // Texy links addresses itself; make_clickable would run over the source and break it.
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
     * Replaces only the callback function in its original place so the order
     * of the other filters at the same priority is preserved (especially
     * shortcode_unautop).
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
     * Gutenberg must not interpret the Texy source as blocks.
     */
    public function disableBlockEditor(bool $useBlockEditor, string $postType): bool
    {
        return in_array($postType, $this->texyPostTypes(), true) ? false : $useBlockEditor;
    }

    /**
     * TinyMCE would reformat the Texy source; in Texy mode the textarea stays.
     */
    public function disableRichEdit(bool $canRichEdit): bool
    {
        return $this->isTexyEditorScreen() ? false : $canRichEdit;
    }

    /**
     * Also disables QuickTags and the media button — both insert HTML into the source.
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
     * Removes the typography filters that would reformat the Texy output.
     *
     * They are removed before `the_content` runs (on `wp`). Other content on
     * the same page gets the same processing manually so it does not lose its
     * paragraphs. The filters are restored at the end of the request.
     */
    public function disableTypographyFilters(): void
    {
        if (is_feed()) {
            // A feed runs all posts through `the_content`; disconnect the
            // filters once, non-Texy content gets typography manually.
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
        // The order matches the standard WordPress pipeline: wptexturize → wpautop.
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
     * REST `content.rendered` does not go through the `wp` action, so the
     * filters are disconnected here. Applies only to a request for a single
     * Texy post; lists stay unchanged.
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
     * Restores the filters (even on a render error) — the request ends, state is put back.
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
     * KSES would strip HTML inside the Texy source in post_content (code
     * samples). It is bypassed only for content_save_pre in a request with a
     * valid nonce that saves a Texy source. The excerpt stays under KSES; it
     * is read via get_the_excerpt (embeds, REST, templates) and therefore
     * must not be stored as raw HTML.
     */
    public function maybeDisableKses(): void
    {
        $postId = $this->requestMarksTexyPostId();

        if ($postId <= 0) {
            return;
        }

        $this->ksesBypassPostId = $postId;

        // content_save_pre receives only the field value, never the post
        // identity, so removing wp_filter_post_kses there would disable
        // KSES for every post saved in this request. Instead KSES runs as
        // core intends and wp_insert_post_data — which knows the post —
        // restores the verified Texy post's source afterwards.
        add_filter('wp_insert_post_data', [$this, 'filterInsertPostData'], 10, 4);
    }

    /**
     * Restore the Texy source of the verified post after KSES ran on it.
     * Any other post saved in the same request keeps core KSES filtering.
     *
     * Core saves revisions and autosaves of the verified post through
     * wp_insert_post() as a `revision` post with its own ID and the
     * verified post in post_parent; those must keep the source whole too,
     * or restoring a revision (or previewing an autosave) loses the HTML
     * code samples KSES stripped. A revision of any other parent does not
     * qualify, so the bypass stays bound to the verified post.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $postarr
     * @param array<string, mixed> $unsanitizedPostarr
     * @return array<string, mixed>
     */
    public function filterInsertPostData(
        array $data,
        array $postarr,
        array $unsanitizedPostarr = [],
        bool $update = false,
    ): array {
        $postId = isset($postarr['ID']) && is_numeric($postarr['ID']) ? (int) $postarr['ID'] : 0;
        $isVerifiedPost = $postId > 0 && $postId === $this->ksesBypassPostId;
        $isVerifiedRevision = ($data['post_type'] ?? null) === 'revision'
            && isset($data['post_parent'])
            && is_numeric($data['post_parent'])
            && (int) $data['post_parent'] === $this->ksesBypassPostId
            && $this->ksesBypassPostId > 0;

        if (
            (!$isVerifiedPost && !$isVerifiedRevision)
            || !isset($unsanitizedPostarr['post_content'])
            || !is_string($unsanitizedPostarr['post_content'])
        ) {
            return $data;
        }

        // wp_insert_post() input is slashed and $data is unslashed. Re-run
        // content_save_pre without KSES so other plugins' filters still
        // apply to the source exactly as they did before. Note this runs
        // those filters a second time for the verified post (core already
        // ran them before wp_insert_post_data); a filter with side effects
        // beyond transforming the value will see the save twice.
        $content = wp_unslash($unsanitizedPostarr['post_content']);
        // Spike: the source goes to post_content_filtered. Core KSES also
        // filters content_filtered_save_pre, so re-run it without KSES for
        // the verified post only. A mistake here can only damage the
        // source; the field is never printed by core.
        $ksesPriority = has_filter('content_filtered_save_pre', 'wp_filter_post_kses');

        if ($ksesPriority !== false) {
            remove_filter('content_filtered_save_pre', 'wp_filter_post_kses', $ksesPriority);
        }

        try {
            $filtered = apply_filters('content_filtered_save_pre', wp_slash($content));
        } finally {
            if ($ksesPriority !== false) {
                add_filter('content_filtered_save_pre', 'wp_filter_post_kses', $ksesPriority);
            }
        }

        // $data is slashed at this point and core unslashes it after the
        // filter, so the source must stay slashed; unslashing it here would
        // make core strip real backslashes (e.g. the \-- closing a Texy
        // code block) on its second unslash.
        $data['post_content_filtered'] = is_string($filtered) ? $filtered : wp_slash($content);

        // post_content holds safe HTML only: render under the post policy
        // and pass through wp_kses_post, so deactivation, RSS, search and
        // foreign plugins never see the raw source.
        $post = get_post($this->ksesBypassPostId);
        $policy = $post instanceof \WP_Post ? $this->policyForPost($post) : wp_texy_policy();
        $html = $this->renderSafely(
            $content,
            $policy,
            $this->locale(),
            $this->settings->renderConfig(),
        );
        $data['post_content'] = wp_slash(wp_kses_post($html));

        return $data;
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
            esc_html__('Process as Texy!', 'wp-texy'),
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
     * Post save (the save_post hook): the snapshot may be recomputed
     * according to the saver if the content changed.
     */
    public function ensurePolicyOnSave(int $postId): void
    {
        $this->ensurePolicy($postId, true);
    }

    /**
     * Evaluates the post policy, stores the snapshot and warms the cache.
     *
     * Snapshot rules:
     * - If the content changed on save and the saver is known, the snapshot is
     *   the intersection of the author's policy and the saver's policy. An
     *   editor without `unfiltered_html` thus cannot save a script into a
     *   trusted post that would render under the author's rights.
     * - Without a content change (cache rebuild, metadata edit, bulk edit) the
     *   narrower snapshot is kept; it never widens itself to the author's
     *   current policy. Promoting the author therefore does not revive
     *   previously escaped content until the author changes and saves the
     *   content themselves.
     * - A programmatic save without a current user does not widen the policy.
     * - Older posts without a content fingerprint are narrowed by the saver
     *   too on the first save; on a rebuild the snapshot is only kept.
     */
    /**
     * Returns true when valid HTML for the whole content is in the cache
     * after the call (warmed now, or already there). The rebuild counts only
     * actually rebuilt posts based on this.
     *
     * An exception never propagates from here: saving a post must not fail
     * because of the policy or the cache. If the narrower snapshot cannot be
     * stored, it tries to store the strictest policy and discard the cache so
     * an older, wider snapshot does not stay in effect (fail closed).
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
                    // Even the emergency write failed; nothing more can be done here.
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
        $contentChanged = $storedHash !== null
            && !PolicyStore::contentHashMatches($storedHash, $post->post_content, $post->post_excerpt);
        $saverId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        if ($fromSave && ($stored === null || $contentChanged)) {
            // A new post or a real content change: the narrower of the
            // author's rights and the rights of whoever is saving decides.
            // No current user (programmatic save) is a guest saver, exactly
            // as wp_texy_effective_policy($postId, 0) reports.
            $snapshot = $authorPolicy->intersect($this->saverPolicy($post, $saverId));
        } elseif ($stored !== null) {
            // The content did not change: the snapshot is kept, only trimmed
            // to the author's current rights
            // and the current definition of its profile. On the first save of
            // an older post without a fingerprint it is additionally narrowed
            // by the saver.
            $snapshot = _wp_texy_resolve_snapshot($stored, $authorPolicy);

            if ($fromSave && $storedHash === null) {
                $snapshot = $snapshot->intersect($this->saverPolicy($post, $saverId));
            }
        } else {
            $snapshot = $authorPolicy;
        }

        if ($stored === null || $stored->fingerprint() !== $snapshot->fingerprint()) {
            if (!PolicyStore::store($postId, $snapshot)) {
                // The write failed without an exception: the older (possibly
                // wider) snapshot must not stay in effect. Emergency: the
                // strictest policy; if even that cannot be stored, at least
                // discard the cache and do not advance the content fingerprint,
                // so the next save tries again.
                if (!PolicyStore::store($postId, _wp_texy_fail_closed_policy())) {
                    $this->cache->forget($postId);

                    return false;
                }
            }
        }

        if ($storedHash !== $contentHash) {
            PolicyStore::storeHash($postId, $contentHash);
        }

        // From here on an error must no longer overwrite the snapshot with
        // the emergency policy: the stored snapshot is valid, only cache
        // warming can fail.
        $snapshotStored = true;

        // The cache is warmed under the policy the render will actually use.
        $policy = $this->policyForPost($post);

        if (!_wp_texy_syntax_cache_usable()) {
            // The old cache could be from another syntax version; never use it.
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

        // The cache is filled even when the policy did not change. Without
        // this, `wp texy cache rebuild` after a flush would regenerate
        // nothing. The error fallback is not cached, though, and the post is
        // not counted as rebuilt.
        $html = $this->tryRender($source, $policy, $locale, $config);

        if ($html === null) {
            return false;
        }

        return $this->cachePut($postId, $fingerprint, $html);
    }

    /**
     * Rebuilds the cache of all Texy posts.
     *
     * Returns the number of posts for which valid HTML for the whole content
     * is in the cache after the rebuild. Posts whose render failed (the
     * fallback is not cached) are not counted — the report must not claim
     * otherwise.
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
     * Policy of the user who is currently saving the content; see
     * `_wp_texy_saver_policy()`, the single path shared with the public
     * `wp_texy_effective_policy()`.
     */
    private function saverPolicy(\WP_Post $post, int $saverId): Policy
    {
        return _wp_texy_saver_policy($post, $saverId);
    }

    /**
     * Content without an author (comments, term descriptions) follows the guest profile.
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
     * A render that returns null on error instead of the fallback.
     *
     * Callers that cache the result can thus tell success from error and
     * never store the error fallback as valid HTML.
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
     * The excerpt is cached in the same record as the full HTML, only with
     * its own fingerprint variant (including the word count). Without the
     * cache every anonymous archive request would re-render the beginning of
     * the source; the error fallback is not cached as a success, just like
     * for the full content.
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

            // The excerpt never outputs the whole source, not even on error.
            return Renderer::excerptFallback($source, $words);
        }

        if ($fingerprint !== null) {
            $this->cachePut($postId, $fingerprint, $html);
        }

        return $html;
    }

    /**
     * Reading the cache must not crash the output; an error simply means a cache miss.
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
     * Writing the cache must not crash the output or discard successfully
     * rendered HTML. Returns whether the record is actually stored.
     */
    private function cachePut(int $postId, string $fingerprint, string $html): bool
    {
        // A preview renders unsaved content under the original post's ID;
        // caching it would evict valid slots of the published post.
        if ($this->isPreview()) {
            return false;
        }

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
                'WP Texy!: render failed (%s): %s',
                $error::class,
                $error->getMessage(),
            ));
        }
    }

    /**
     * Applies the removed wptexturize to non-Texy content.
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
     * Applies the removed wpautop at priority 10, i.e. after any active
     * wptexturize. Content rendered through Texy already has paragraphs and
     * does not get wpautop.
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

    /**
     * Post ID of a save request that marks Texy and verifies the nonce, or 0.
     */
    private function requestMarksTexyPostId(): int
    {
        if (!isset($_POST['_wp_texy']) || $_POST['_wp_texy'] !== '1') {
            return 0;
        }

        $postId = isset($_POST['post_ID']) && is_string($_POST['post_ID'])
            ? (int) $_POST['post_ID']
            : 0;

        // The nonce is bound to a specific post; without an ID it cannot be verified.
        if ($postId <= 0 || !current_user_can('edit_post', $postId)) {
            return 0;
        }

        $post = get_post($postId);

        if (
            !$post instanceof \WP_Post
            || !in_array($post->post_type, $this->texyPostTypes(), true)
        ) {
            return 0;
        }

        $nonce = isset($_POST['wp_texy_nonce']) && is_string($_POST['wp_texy_nonce'])
            ? $_POST['wp_texy_nonce']
            : '';

        return $nonce !== '' && wp_verify_nonce($nonce, 'wp_texy_save_' . $postId) !== false
            ? $postId
            : 0;
    }

    private function isArchiveView(): bool
    {
        return (is_archive() || is_home() || is_search()) && !is_feed();
    }

    /**
     * Are we on the editor screen of a Texy post type?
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
