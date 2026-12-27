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
 * - the Texy source lives in post_content_filtered, post_content holds
 *   safe fallback HTML (see FilteredSourceStore); legacy posts with the
 *   source still in post_content keep rendering until migrated,
 * - full rendering only on the single post view; archives get a text excerpt
 *   without raw Texy syntax (full archive rendering will come with the cache),
 * - KSES is bypassed only for the filtered source field of a Texy post,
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

    private FilteredSourceStore $sourceStore;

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

    /** @var array<int, int> REST requests (object IDs) that disconnected the typography filters. */
    private array $restTypographyRequests = [];

    /**
     * Guest HTML rendered for pending comments in this request, by comment ID.
     *
     * Core strips every tag from a pending comment preview when the
     * commenter did not consent to the comment cookies
     * (`show_pending_links`): Walker_Comment does it in the `comment_text`
     * chain at priority 40, the `core/comment-content` block after the
     * chain. The strip exists to remove links from unapproved comments,
     * but it also destroys the Texy formatting and shows the raw source
     * glued into one paragraph. Keeping our own rendered HTML lets the
     * preview restore the formatting with links unwrapped, without
     * resurrecting markup other filters may have added after us.
     *
     * @var array<int, string>
     */
    private array $pendingCommentHtml = [];

    /** Post ID whose save request verified the Texy nonce. */
    private int $verifiedPostId = 0;

    /** Whether that verified request marks the post as Texy. */
    private bool $verifiedMarksTexy = false;

    private function __construct()
    {
        $this->settings = new Settings();
        $this->cache = new Cache();
        $this->sourceStore = new FilteredSourceStore(
            fn (): int => $this->verifiedPostId,
            fn (): bool => $this->verifiedMarksTexy,
            fn (string $source, int $postId, int $authorId): string => $this->fallbackHtml($source, $postId, $authorId),
        );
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
        add_action('init', [$this, 'verifySaveRequest'], 99);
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
        // Priority 41: after Walker_Comment::filter_comment_text (40),
        // which strips every tag from a pending comment preview in
        // classic themes; restore the Texy formatting without links.
        add_filter('comment_text', [$this, 'restorePendingComment'], 41, 2);
        // The comment-content block strips the tags after the
        // comment_text chain, so its output needs the same restore.
        add_filter('render_block_core/comment-content', [$this, 'filterPendingCommentBlock'], 10, 3);
        // Priority 9: before the save-time KSES chain (wp_filter_kses at
        // 10, balanceTags at 50), which would mangle the Texy source:
        // atomic elements such as <textarea> are removed together with
        // the text between the tags, a `<?php` code sample is eaten up
        // to the next `>`, and disallowed tags in code samples vanish.
        // See protectGuestSource().
        add_filter('pre_comment_content', [$this, 'protectCommentSource'], 9);
        add_filter('pre_term_description', [$this, 'protectTermDescriptionSource'], 9);
        add_filter('term_description', [$this, 'filterTermDescription'], 9, 3);
        add_filter('use_block_editor_for_post_type', [$this, 'disableBlockEditor'], 10, 2);
        add_filter('user_can_richedit', [$this, 'disableRichEdit']);
        add_filter('wp_editor_settings', [$this, 'texyEditorSettings'], 10, 2);
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'saveMetaBox'], 10, 3);
        add_action('save_post', [$this, 'ensurePolicyOnSave'], 20);
        $this->sourceStore->register();
        add_action('rest_api_init', [$this, 'registerRestFields']);
        foreach ($this->texyPostTypes() as $postType) {
            add_filter('rest_pre_insert_' . $postType, [$this, 'restPreInsert'], 10, 2);
        }
        // before/after_callbacks bracket every dispatch that reaches a
        // handler — serve_request, batch, embeds and rest_do_request()
        // alike — unlike rest_post_dispatch, which rest_do_request()
        // never fires and batch/embed fire per sub-request.
        add_filter('rest_request_before_callbacks', [$this, 'restDisableTypography'], 10, 3);
        add_filter('rest_request_after_callbacks', [$this, 'restRestoreTypography'], 10, 3);
        // Captures the actual result of WordPress transformations so the
        // origin check does not have to re-run foreign filters.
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
     * Invalidates the cache after a plugin upgrade (engine or output template change).
     */
    public function maybeUpgrade(): void
    {
        if (get_option(self::VERSION_OPTION) === WP_TEXY_VERSION) {
            return;
        }

        $this->cache->bumpEpoch();
        // The foreign-content source hash index is obsolete: post_content
        // now holds safe HTML, so there is no stored source to guard.
        delete_option('wp_texy_source_hashes');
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
            // Foreign content, or a Texy post's fallback HTML passed
            // without setup_postdata(): post_content is safe HTML now,
            // so there is no stored source to guard here.
            return $content;
        }

        // For a password-protected post WordPress sends the form to the
        // filter, never the content. It must not be overwritten by
        // rendering, or the content would leak.
        if (post_password_required($post)) {
            return $content;
        }

        $sourceSegment = $this->sourceSegmentFor($content, $post);

        if ($sourceSegment === null) {
            if ($this->isArchiveView() && $this->matchesArchiveContent(trim($content), $post)) {
                $sourceSegment = FilteredSourceStore::sourceForPost($post);
            } else {
                // Unverified content must not pass as raw HTML. Let it go
                // through the standard post KSES.
                return $this->sanitizeUnverifiedContent($content);
            }
        }

        $this->texyRendered = true;

        $locale = $this->locale();
        $config = $this->settings->renderConfig();
        $policy = $this->policyForPost($post);

        if ($this->isArchiveView()) {
            return $this->renderExcerptSafely(
                $post->ID,
                $this->archiveSource($post),
                $policy,
                $locale,
                (int) $this->settings->get('excerpt_words'),
                $config,
            );
        }

        // `$content` is a segment of the fallback HTML already split on
        // <!--more--> and <!--nextpage-->; render the matching source
        // segment so pagination and the teaser keep working.
        $source = $sourceSegment;

        if (!_wp_texy_syntax_cache_usable()) {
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
            return Renderer::fallback($source);
        }

        $this->cachePut($post->ID, $fingerprint, $html);

        return $html;
    }

    /**
     * The source segment matching a fallback-HTML segment WordPress
     * passed to the_content, or null when the string cannot have come
     * from this post's stored fallback HTML.
     */
    private function sourceSegmentFor(string $content, \WP_Post $post): ?string
    {
        $candidate = trim($content);

        if ($candidate === '') {
            return null;
        }

        foreach ($this->segmentPairs($post) as [$fallback, $source]) {
            if ($candidate === trim($fallback)) {
                return $source;
            }
        }

        return null;
    }

    /**
     * Pairs of fallback-HTML segment => source segment for every shape
     * WordPress can produce from the stored post: whole content, pages
     * after <!--nextpage-->, teaser/detail/noteaser after <!--more-->.
     * For a legacy post fallback and source are the same string.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function segmentPairs(\WP_Post $post): array
    {
        $source = FilteredSourceStore::sourceForPost($post);
        $fallback = $post->post_content;
        $sourcePages = $this->expectedPages($source, $post);
        $fallbackPages = $this->expectedPages($fallback, $post);

        if (count($sourcePages) !== count($fallbackPages)) {
            return $this->withExcerptPairVariants([[$fallback, $source]]);
        }

        $pairs = [[$fallback, $source]];
        $anchor = '<span id="more-' . $post->ID . '"></span>';

        foreach ($sourcePages as $index => $sourcePage) {
            $fallbackPage = $fallbackPages[$index];
            $pairs[] = [$fallbackPage, $sourcePage];

            foreach ($this->morePageVariants($fallbackPage) as $fallbackVariant) {
                $fallbackMore = $this->splitMore($fallbackVariant);
                $sourceMore = $this->splitMore($sourcePage);

                if ($fallbackMore === null || $sourceMore === null) {
                    continue;
                }

                $pairs[] = [$fallbackMore[0], $sourceMore[0]];
                $pairs[] = [$fallbackMore[0] . $anchor . $fallbackMore[1], $sourceMore[0] . $anchor . $sourceMore[1]];
                $pairs[] = [$anchor . $fallbackMore[1], $anchor . $sourceMore[1]];
                $pairs[] = [$this->balanceTags($fallbackMore[0]), $sourceMore[0]];
            }
        }

        return $this->withExcerptPairVariants($pairs);
    }

    /**
     * wp_trim_excerpt() strips shortcodes and block markup from the
     * content before the_content runs, so the fallback segment may
     * arrive in that reduced shape; it still pairs with the full source.
     *
     * @param list<array{0: string, 1: string}> $pairs
     * @return list<array{0: string, 1: string}>
     */
    private function withExcerptPairVariants(array $pairs): array
    {
        $variants = [];

        foreach ($pairs as [$fallback, $source]) {
            $variants[] = [$fallback, $source];

            if (!function_exists('strip_shortcodes')) {
                continue;
            }

            $current = strip_shortcodes($fallback);
            $variants[] = [$current, $source];

            if (function_exists('excerpt_remove_blocks')) {
                $current = excerpt_remove_blocks($current);
                $variants[] = [$current, $source];

                if (function_exists('excerpt_remove_footnotes')) {
                    $variants[] = [excerpt_remove_footnotes($current), $source];
                }
            }
        }

        return $variants;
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
        $source = FilteredSourceStore::sourceForPost($post);

        return function_exists('strip_shortcodes')
            ? strip_shortcodes($source)
            : $source;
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

        return $teaser !== null && $this->sourceSegmentFor($teaser, $post) !== null;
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
     * Keeps a comment source intact through the save-time KSES chain;
     * see protectGuestSource().
     */
    public function protectCommentSource(string $commentText): string
    {
        if ($this->settings->get('comments') !== true) {
            return $commentText;
        }

        return self::protectGuestSource($commentText);
    }

    /**
     * Same protection for a term description source.
     */
    public function protectTermDescriptionSource(string $description): string
    {
        if ($this->settings->get('terms') !== true) {
            return $description;
        }

        return self::protectGuestSource($description);
    }

    /**
     * Encodes every tag-like `<` as an entity, so WordPress 7.2
     * `wp_kses()` on save cannot mangle the Texy source.
     *
     * KSES reads the source as HTML: atomic elements (`textarea`,
     * `script`, …) are removed together with the text between their
     * tags, a `<?php` code sample is one bogus tag up to the next `>`
     * (in Petr's live comment it ate the whole beginning of the code
     * block up to the `>` of a `<script>` mentioned in a PHP comment),
     * `<!…>` declarations vanish, and disallowed tags in code samples
     * (`<div>`) lose their tags. Encoding the `<` of anything that
     * could start a tag, a closing tag, a declaration or a processing
     * instruction leaves KSES only text: it then encodes the matching
     * `>` and every stray `<`, `>` and `&` as entities, which
     * unprotectGuestSource() decodes back for the guest render.
     *
     * The stored form stays safe without the plugin: a browser shows
     * `&lt;textarea&gt;` as text, never as an element, so deactivation
     * or switching Texy comments off cannot turn a stored comment into
     * raw HTML. Encoding only a literal `<` makes the filter
     * idempotent: editing and re-saving a stored comment (which shows
     * the entities) does not double-encode it.
     */
    private static function protectGuestSource(string $source): string
    {
        return preg_replace('~<(?=[A-Za-z/!?])~', '&lt;', $source) ?? $source;
    }

    /**
     * Inverse of protectGuestSource() for the guest render.
     *
     * The stored form carries the entities the save-time KSES chain
     * produced: `&lt;` for every `<`, `&gt;` for every `>` (so an
     * arrow in a code sample is stored as `-&gt;`) and `&amp;` for a
     * bare `&`. Decoding exactly these three restores the source
     * before Texy runs (renderGuestContent()), where the guest profile
     * escapes raw HTML, so code samples show `<?php`, `->`, `?>` and
     * `<script>` as text instead of the entities (`-&amp;gt;`). A
     * deliberately written entity is indistinguishable from the KSES
     * encoding in the stored form and decodes the same way; writing it
     * double-encoded (`&amp;lt;`) keeps the literal entity in code.
     * Other entities (`&copy;`, `&#65;`) pass through untouched. This
     * cannot smuggle raw HTML through: whatever the decode produces,
     * the guest profile escapes it.
     */
    private static function unprotectGuestSource(string $source): string
    {
        return strtr($source, [
            '&lt;' => '<',
            '&gt;' => '>',
            '&amp;' => '&',
        ]);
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

            $html = $this->renderGuestContent($commentText);
        } catch (Throwable $error) {
            $this->logRenderError($error);

            $html = Renderer::fallback($commentText);
        }

        $pendingId = $this->pendingCommentId($comment);

        if ($pendingId !== null) {
            // The same pending comment can pass through this filter more
            // than once in a request, and a later pass may receive text
            // core already stripped of tags. Rendering that plain text
            // again yields paragraphs without the Texy formatting, and
            // storing it would overwrite the full guest HTML the preview
            // restore depends on. Keep whichever render carries more
            // markup; the first full render wins over a degraded one.
            $stored = $this->pendingCommentHtml[$pendingId] ?? null;

            if ($stored === null || substr_count($html, '<') > substr_count($stored, '<')) {
                $this->pendingCommentHtml[$pendingId] = $html;
            }
        }

        return $html;
    }

    /**
     * Restores Texy formatting core stripped from a pending comment.
     *
     * Runs after Walker_Comment::filter_comment_text() (priority 40) in
     * classic themes. Only acts when the incoming text really was
     * stripped (no formatting tags left, paragraphs aside) and core
     * would strip it again
     * (`show_pending_links` off), and only ever returns our own guest
     * HTML with links unwrapped: an unapproved comment must not gain a
     * clickable spam link in its preview.
     */
    public function restorePendingComment(string $commentText, mixed $comment = null): string
    {
        try {
            $html = $this->pendingCommentPreview($commentText, $this->pendingCommentId($comment));

            return $html ?? $commentText;
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return $commentText;
        }
    }

    /**
     * Same restore for the `core/comment-content` block output.
     *
     * The block applies `comment_text`, then strips every tag from a
     * pending comment when `show_pending_links` is off, and wraps the
     * result with the moderation note in a div. Replace only the
     * stripped comment body inside that wrapper; the note and the
     * wrapper attributes stay exactly as core rendered them.
     */
    public function filterPendingCommentBlock(string $blockContent, mixed $parsedBlock = null, mixed $block = null): string
    {
        try {
            if ($this->settings->get('comments') !== true || $this->showPendingLinks()) {
                return $blockContent;
            }

            $commentId = $this->blockCommentId($block);

            if ($commentId === null || !isset($this->pendingCommentHtml[$commentId])) {
                return $blockContent;
            }

            $matched = preg_match(
                '~^\s*(<div\b[^>]*>)'
                . '(<p><em class="comment-awaiting-moderation">.*?</em></p>'
                . '|<p class="comment-awaiting-moderation">.*?</p>)?'
                . '(.*)(</div>)\s*$~s',
                $blockContent,
                $parts,
            );

            if ($matched !== 1 || $this->containsFormattingTags($parts[3])) {
                return $blockContent;
            }

            return $parts[1] . $parts[2] . $this->unwrapLinks($this->pendingCommentHtml[$commentId]) . $parts[4];
        } catch (Throwable $error) {
            $this->logRenderError($error);

            return $blockContent;
        }
    }

    /**
     * Our link-less guest HTML for a stripped pending comment, if any.
     */
    private function pendingCommentPreview(string $strippedText, ?int $commentId): ?string
    {
        if ($commentId === null || $this->settings->get('comments') !== true || $this->showPendingLinks()) {
            return null;
        }

        if (!isset($this->pendingCommentHtml[$commentId]) || $this->containsFormattingTags($strippedText)) {
            return null;
        }

        return $this->unwrapLinks($this->pendingCommentHtml[$commentId]);
    }

    /**
     * ID of a comment awaiting moderation, null for anything else.
     */
    private function pendingCommentId(mixed $comment): ?int
    {
        if (!is_object($comment) || !isset($comment->comment_ID, $comment->comment_approved)) {
            return null;
        }

        if ((string) $comment->comment_approved !== '0') {
            return null;
        }

        $commentId = (int) $comment->comment_ID;

        return $commentId > 0 ? $commentId : null;
    }

    /**
     * Comment ID from a block instance's context, if present.
     */
    private function blockCommentId(mixed $block): ?int
    {
        if (!is_object($block) || !isset($block->context) || !is_array($block->context)) {
            return null;
        }

        $commentId = (int) ($block->context['commentId'] ?? 0);

        return $commentId > 0 ? $commentId : null;
    }

    /**
     * Whether core keeps links in a pending comment preview.
     *
     * Mirrors core: links stay only when the commenter consented to the
     * comment cookies. Without the core function, fail closed and treat
     * links as hidden.
     */
    private function showPendingLinks(): bool
    {
        if (!function_exists('wp_get_current_commenter')) {
            return false;
        }

        $commenter = wp_get_current_commenter();
        $author = $commenter['comment_author'] ?? '';

        return is_string($author) && $author !== '';
    }

    /**
     * Whether the text carries formatting markup beyond paragraphs.
     *
     * After core strips a pending comment, `wpautop` may still run over
     * the plain text (a theme or another filter re-adding it after the
     * strip), leaving `<p>` and `<br>` tags behind. That output is just
     * as stripped as tag-less text — bold, lists and code blocks are
     * gone — so paragraph tags alone must not block the restore. Any
     * other tag means real formatting survived and stays untouched.
     */
    private function containsFormattingTags(string $text): bool
    {
        $withoutParagraphs = preg_replace('~</?(?:p|br)\b[^>]*>~i', '', $text) ?? $text;

        return preg_match('~<[a-z][^>]*>~i', $withoutParagraphs) === 1;
    }

    /**
     * Removes link markup, keeping the link text as plain text.
     */
    private function unwrapLinks(string $html): string
    {
        do {
            $unwrapped = preg_replace('~<a\b[^>]*>(.*?)</a>~is', '$1', $html) ?? $html;
            $changed = $unwrapped !== $html;
            $html = $unwrapped;
        } while ($changed);

        return $html;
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
        // The admin comment reply box ('replycontent' on the post screen)
        // writes Texy source too once Texy comments are enabled; its HTML
        // QuickTags would insert markup the guest profile then strips.
        $isCommentReply = $editorId === 'replycontent'
            && $this->settings->get('comments') === true;

        if (
            !$isCommentReply
            && ($editorId !== 'content' || (!$this->isTexyEditorScreen() && !$this->isTexyCommentEditorScreen()))
        ) {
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
     *
     * Hooked to `rest_request_before_callbacks`, which core fires for
     * every dispatch that matched a handler — a served request, a batch
     * sub-request, an embed and a bare `rest_do_request()` alike — and
     * `rest_request_after_callbacks` fires after the handler even when
     * it returned an error. Requests that fail authentication or match
     * no route never reach either hook and never disconnect anything.
     * The request stack keeps the filters disconnected while an outer
     * Texy dispatch is still running and an inner one (embed, batch,
     * a handler calling `rest_do_request()`) finishes first.
     */
    public function restDisableTypography(mixed $response, mixed $handler, mixed $request): mixed
    {
        if (!$request instanceof \WP_REST_Request) {
            return $response;
        }

        $route = $request->get_route();

        if (preg_match('~^/wp/v2/[a-z0-9_-]+/(\d+)$~', $route, $matches) !== 1) {
            return $response;
        }

        $post = get_post((int) $matches[1]);

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($post->ID)) {
            return $response;
        }

        $this->restTypographyRequests[] = spl_object_id($request);
        $this->removeTypographyFilters();

        return $response;
    }

    public function restRestoreTypography(mixed $response, mixed $handler, mixed $request): mixed
    {
        // after_callbacks fires for every handler, also ones that never
        // disconnected anything (a plain post inside a Texy dispatch):
        // only a request that disconnected counts towards restoring.
        if ($request instanceof \WP_REST_Request) {
            $key = array_search(spl_object_id($request), $this->restTypographyRequests, true);

            if ($key !== false) {
                unset($this->restTypographyRequests[$key]);
            }
        }

        if ($this->restTypographyRequests === []) {
            $this->restoreTypographyFilters();
        }

        return $response;
    }

    /**
     * Restores the filters (even on a render error) — the request ends, state is put back.
     */
    public function restoreTypographyFilters(): void
    {
        $this->restTypographyRequests = [];
        remove_filter('the_content', [$this, 'applyRemovedWpautop'], 10);

        foreach ($this->removedTypographyFilters as $filter) {
            add_filter($filter['hook'], $filter['callback'], $filter['priority']);
        }

        $this->removedTypographyFilters = [];
    }

    /**
     * Verifies a classic-editor save request (metabox nonce bound to the
     * post, edit_post capability, Texy post type) and remembers whether
     * it marks the post as Texy. FilteredSourceStore uses this to tell a
     * form save (source arrives in post_content) from every other save
     * (stored source wins). KSES itself is never disabled: core filters
     * both fields and the store restores only the filtered source of a
     * Texy post, a field core never prints.
     */
    public function verifySaveRequest(): void
    {
        [$postId, $marksTexy] = $this->requestTexySave();
        $this->verifiedPostId = $postId;
        $this->verifiedMarksTexy = $marksTexy;
    }

    /**
     * Backwards-compatible name; the request verification above is what
     * used to scope the KSES bypass.
     */
    public function maybeDisableKses(): void
    {
        $this->verifySaveRequest();
    }

    /**
     * Delegates to FilteredSourceStore; kept public for tests and as the
     * single wp_insert_post_data entry point of the plugin.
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
        return $this->sourceStore->filterInsertPostData($data, $postarr, $unsanitizedPostarr, $update);
    }

    /**
     * Safe fallback HTML stored in post_content: the source rendered
     * under the post policy, passed through wp_kses_post(), with the
     * <!--more-->/<!--nextpage--> markers reinserted between segments
     * so WordPress pagination and teasers keep working without the
     * plugin. KSES runs per segment because it would strip the markers.
     */
    public function fallbackHtml(string $source, int $postId, int $authorId): string
    {
        if ($source === '') {
            return '';
        }

        $post = $postId > 0 ? get_post($postId) : null;
        $policy = $post instanceof \WP_Post
            ? $this->policyForPost($post)
            : wp_texy_policy(['author_id' => $authorId]);
        $locale = $this->locale();
        $config = $this->settings->renderConfig();

        $parts = preg_split(
            '/(<!--\s*(?:more(?:\s[^>]*)?|nextpage|noteaser)\s*-->|<!--\s*\/?wp:(?:more|nextpage)(?:\s[^>]*)?-->)/',
            $source,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );

        if (!is_array($parts)) {
            $parts = [$source];
        }

        $html = '';

        foreach ($parts as $part) {
            if (preg_match('/^<!--\s*(?:more|nextpage|noteaser)\b/', $part) === 1
                || preg_match('/^<!--\s*\/?wp:(?:more|nextpage)\b/', $part) === 1
            ) {
                $html .= $part;
                continue;
            }

            if (trim($part) === '') {
                continue;
            }

            $rendered = $this->renderSafely($part, $policy, $locale, $config);
            $html .= function_exists('wp_kses_post') ? wp_kses_post($rendered) : $rendered;
        }

        return $html;
    }

    /**
     * REST field with the Texy source. Reading it requires edit_post on
     * the post (the source may contain hidden notes); writing goes
     * through restPreInsert(), so content.raw stays safe HTML and an
     * editor integration never has to guess where the source lives.
     */
    public function registerRestFields(): void
    {
        foreach ($this->texyPostTypes() as $postType) {
            if (!register_rest_field($postType, 'texy_source', [
                'get_callback' => function (array $object): ?string {
                    $postId = isset($object['id']) && is_numeric($object['id']) ? (int) $object['id'] : 0;
                    $post = $postId > 0 ? get_post($postId) : null;

                    if (!$post instanceof \WP_Post || !PostMeta::isTexy($postId)
                        || !current_user_can('edit_post', $postId)
                    ) {
                        return null;
                    }

                    return FilteredSourceStore::sourceForPost($post);
                },
                'update_callback' => static fn (): bool => true,
                'schema' => [
                    'description' => __('Texy! source of the post.', 'wp-texy'),
                    'type' => ['string', 'null'],
                    'context' => ['view', 'edit'],
                ],
            ])) {
                continue;
            }
        }
    }

    /**
     * A REST create/update carrying texy_source: the source goes to the
     * filtered field, the post is flagged, and post_content becomes the
     * safe fallback HTML. This also covers a brand-new post without an
     * ID yet. A REST update of a Texy post without texy_source keeps the
     * stored source (FilteredSourceStore regenerates the fallback).
     */
    public function restPreInsert(mixed $preparedPost, mixed $request): mixed
    {
        if (!is_object($preparedPost) || !$request instanceof \WP_REST_Request) {
            return $preparedPost;
        }

        if (!$request->has_param('texy_source')) {
            return $preparedPost;
        }

        $source = $request->get_param('texy_source');

        if (!is_string($source)) {
            return $preparedPost;
        }

        $postId = isset($preparedPost->ID) && is_numeric($preparedPost->ID) ? (int) $preparedPost->ID : 0;
        $authorId = isset($preparedPost->post_author) && is_numeric($preparedPost->post_author)
            ? (int) $preparedPost->post_author
            : (function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);

        /** @var \stdClass $prepared */
        $prepared = $preparedPost;
        $prepared->post_content_filtered = $source;
        $prepared->post_content = $this->fallbackHtml($source, $postId, $authorId);

        $meta = isset($prepared->meta_input) && is_array($prepared->meta_input)
            ? $prepared->meta_input
            : [];
        $meta[PostMeta::FLAG] = 1;
        $prepared->meta_input = $meta;

        return $preparedPost;
    }

    /**
     * Legacy flagged posts whose source still sits in post_content.
     *
     * @return list<int>
     */
    public function legacyPostIds(): array
    {
        $ids = [];

        foreach ($this->cache->texyPostIds() as $postId) {
            $post = get_post($postId);

            if ($post instanceof \WP_Post && FilteredSourceStore::isLegacy($post)) {
                $ids[] = $postId;
            }
        }

        return $ids;
    }

    /**
     * Converts legacy posts to the filtered-source format. Idempotent:
     * already converted posts are skipped, so re-running is a no-op and
     * an interrupted run simply continues where it stopped. Without
     * $apply nothing is written (dry-run). A post whose write fails or
     * does not convert is reported in `failed` and the batch continues
     * with the rest; it stays legacy, so a later run retries it.
     * Current site only: on multisite run the command per site
     * (`wp --url=… texy migrate-filtered --apply`).
     *
     * @return array{ids: list<int>, converted: int, failed: list<int>}
     */
    public function migrateFilteredSource(bool $apply): array
    {
        $ids = $this->legacyPostIds();
        $converted = 0;
        $failed = [];

        if ($apply) {
            foreach ($ids as $postId) {
                $post = get_post($postId);

                if (!$post instanceof \WP_Post) {
                    $failed[] = $postId;
                    continue;
                }

                // Saving the legacy content back through wp_update_post
                // lets FilteredSourceStore move it to the filtered field
                // and regenerate the fallback HTML, exactly like the
                // next regular save would.
                $updated = wp_update_post(wp_slash([
                    'ID' => $postId,
                    'post_content' => $post->post_content,
                ]), true);

                $after = $updated instanceof \WP_Error || $updated === 0 ? null : get_post($postId);

                if ($after instanceof \WP_Post && !FilteredSourceStore::isLegacy($after)) {
                    $converted++;
                } else {
                    $failed[] = $postId;
                }
            }
        }

        return ['ids' => $ids, 'converted' => $converted, 'failed' => $failed];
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
        $source = FilteredSourceStore::sourceForPost($post);

        $authorPolicy = wp_texy_policy(['author_id' => (int) $post->post_author]);
        $stored = PolicyStore::forPost($postId);
        $contentHash = PolicyStore::contentHash($source, $post->post_excerpt);
        $storedHash = PolicyStore::hashForPost($postId);
        $contentChanged = $storedHash !== null
            && !PolicyStore::contentHashMatches($storedHash, $source, $post->post_excerpt);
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

        // The fallback HTML in post_content must follow the snapshot
        // just stored (the insert-time fallback used the previous one),
        // and a cache rebuild refreshes it after policy/settings
        // changes. Legacy posts are left alone until migrated: their
        // post_content still is the source.
        $this->refreshFallbackHtml($post, $source);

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
     * Rewrites post_content with fresh fallback HTML when it differs.
     * Direct DB write: wp_update_post would re-enter the save pipeline
     * (and this method) for a derived value.
     */
    private function refreshFallbackHtml(\WP_Post $post, string $source): void
    {
        if ($post->post_content_filtered === '') {
            return;
        }

        $fallback = $this->fallbackHtml($source, $post->ID, (int) $post->post_author);

        if ($fallback === $post->post_content) {
            return;
        }

        global $wpdb;

        if (!$wpdb instanceof \wpdb) {
            return;
        }

        $wpdb->update($wpdb->posts, ['post_content' => $fallback], ['ID' => $post->ID]);

        if (function_exists('clean_post_cache')) {
            clean_post_cache($post->ID);
        }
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
        // Tag-like `<` was stored encoded so the save-time KSES chain
        // could not eat the source; restore it (and the entities KSES
        // made of stray `<`, `>` and `&`) and let the guest profile
        // escape the tags.
        $source = self::unprotectGuestSource($source);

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
     * A verified classic-editor save request: [post ID, marks Texy].
     * The nonce is bound to the post; without an ID it cannot be
     * verified. An unchecked checkbox is a verified request too (it
     * converts the post back to plain), so the checkbox value is read
     * only after the nonce passes.
     *
     * @return array{0: int, 1: bool}
     */
    private function requestTexySave(): array
    {
        $postId = isset($_POST['post_ID']) && is_string($_POST['post_ID'])
            ? (int) $_POST['post_ID']
            : 0;

        if ($postId <= 0 || !current_user_can('edit_post', $postId)) {
            return [0, false];
        }

        $post = get_post($postId);

        if (
            !$post instanceof \WP_Post
            || !in_array($post->post_type, $this->texyPostTypes(), true)
        ) {
            return [0, false];
        }

        $nonce = isset($_POST['wp_texy_nonce']) && is_string($_POST['wp_texy_nonce'])
            ? $_POST['wp_texy_nonce']
            : '';

        if ($nonce === '' || wp_verify_nonce($nonce, 'wp_texy_save_' . $postId) === false) {
            return [0, false];
        }

        return [$postId, isset($_POST['_wp_texy']) && $_POST['_wp_texy'] === '1'];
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

        return in_array($screen->post_type ?? null, $this->texyPostTypes(), true);
    }

    /**
     * Are we editing a comment while Texy comments are enabled?
     *
     * Core renders the comment form through wp_editor() with the same
     * editor id ('content') as the post editor and with HTML QuickTags;
     * those buttons would insert HTML into the Texy source, so the
     * editor settings above strip them on this screen only.
     */
    private function isTexyCommentEditorScreen(): bool
    {
        if ($this->settings->get('comments') !== true || !function_exists('get_current_screen')) {
            return false;
        }

        $screen = get_current_screen();

        if ($screen === null) {
            return false;
        }

        return ($screen->id ?? null) === 'comment' || ($screen->base ?? null) === 'comment';
    }

    private function locale(): string
    {
        return function_exists('get_locale') ? (string) get_locale() : Renderer::DEFAULT_LOCALE;
    }
}
