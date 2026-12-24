<?php

declare(strict_types=1);

namespace WpTexy\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;

/**
 * Skutečný WordPress pipeline: <!--more-->, <!--nextpage-->, <!--noteaser-->, shortcody.
 *
 * Ověřuje, že obsah, který WordPress sám vyrobil z Texy zdroje, projde kontrolou
 * původu a vykreslí se, a že archiv dostane výpis bez surové Texy syntaxe.
 * Vyžaduje WP_LOAD_PATH; bez něj se testy přeskočí.
 */
final class ContentPipelineIntegrationTest extends TestCase
{
    /** @var list<int> */
    private array $postIds = [];

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        if (!defined('WP_TEXY_INTEGRATION_AVAILABLE') || WP_TEXY_INTEGRATION_AVAILABLE !== true) {
            self::markTestSkipped('Activate WP Texy! in the WP_LOAD_PATH installation to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->postIds as $postId) {
            wp_delete_post($postId, true);
        }

        $this->postIds = [];

        if ($this->userIds !== []) {
            require_once ABSPATH . 'wp-admin/includes/user.php';

            foreach ($this->userIds as $userId) {
                wp_delete_user($userId);
            }

            $this->userIds = [];
        }
    }

    /**
     * @param array<string, mixed> $args
     */
    private function createPost(string $content, array $args = []): \WP_Post
    {
        $postId = wp_insert_post([
            'post_title' => 'WP Texy pipeline',
            'post_content' => wp_slash($content),
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => 1,
            ...$args,
        ], true);

        if (is_wp_error($postId)) {
            self::fail('Nepodařilo se vytvořit příspěvek: ' . $postId->get_error_message());
        }

        update_post_meta((int) $postId, '_wp_texy', 1);
        $this->postIds[] = (int) $postId;

        $post = get_post((int) $postId);
        self::assertInstanceOf(\WP_Post::class, $post);

        return $post;
    }

    private function createUntrustedAuthor(): int
    {
        $suffix = strtolower(wp_generate_password(12, false, false));

        $userId = wp_insert_user([
            'user_login' => 'wp_texy_' . $suffix,
            'user_pass' => wp_generate_password(32),
            'user_email' => 'wp_texy_' . $suffix . '@example.com',
            'role' => 'author',
        ]);

        if (is_wp_error($userId)) {
            self::fail('Nepodařilo se vytvořit autora: ' . $userId->get_error_message());
        }

        $this->userIds[] = (int) $userId;

        return (int) $userId;
    }

    /**
     * Vloží příspěvek se surovým HTML obsahem, jako při Texy uložení bez KSES.
     */
    private function createRawPost(string $content, int $authorId): \WP_Post
    {
        $hadKses = has_filter('content_save_pre', 'wp_filter_post_kses') !== false;

        if ($hadKses) {
            remove_filter('content_save_pre', 'wp_filter_post_kses');
        }

        try {
            $postId = wp_insert_post([
                'post_title' => 'WP Texy raw content',
                'post_content' => wp_slash($content),
                'post_status' => 'publish',
                'post_type' => 'post',
                'post_author' => $authorId,
            ], true);
        } finally {
            if ($hadKses) {
                add_filter('content_save_pre', 'wp_filter_post_kses');
            }
        }

        if (is_wp_error($postId)) {
            self::fail('Nepodařilo se vytvořit příspěvek: ' . $postId->get_error_message());
        }

        update_post_meta((int) $postId, '_wp_texy', 1);
        $this->postIds[] = (int) $postId;

        $post = get_post((int) $postId);
        self::assertInstanceOf(\WP_Post::class, $post);

        return $post;
    }

    /**
     * Nasimuluje požadavek uložení Texy příspěvku autorem bez unfiltered_html:
     * aktuální uživatel, KSES filtry podle jeho práv, nonce v $_POST a
     * registrace KSES bypassu pluginem, jako při init v adminu.
     *
     * @return array{0: int, 1: array<string, mixed>} Původní uživatel a $_POST pro endTexySaveRequest().
     */
    private function beginTexySaveRequest(int $authorId, \WP_Post $post): array
    {
        $oldUser = get_current_user_id();
        $oldPost = $_POST;

        self::assertFalse(user_can($authorId, 'unfiltered_html'));
        self::assertTrue(user_can($authorId, 'edit_post', $post->ID));

        wp_set_current_user($authorId);
        kses_init();
        $_POST = [
            '_wp_texy' => '1',
            'post_ID' => (string) $post->ID,
            'wp_texy_nonce' => wp_create_nonce('wp_texy_save_' . $post->ID),
        ];

        Plugin::instance()->maybeDisableKses();

        return [$oldUser, $oldPost];
    }

    /**
     * @param array{0: int, 1: array<string, mixed>} $saved
     */
    private function endTexySaveRequest(array $saved): void
    {
        [ $oldUser, $oldPost ] = $saved;

        $_POST = $oldPost;
        wp_set_current_user($oldUser);
        // Vyčistit ověřený stav požadavku, store hook zůstává registrovaný.
        Plugin::instance()->maybeDisableKses();
        kses_init();
    }

    /**
     * Spustí callback v dotazu, jako by se zobrazoval detail (nebo archiv).
     *
     * @param callable(): string $callback
     */
    private function inQuery(\WP_Post $post, bool $singular, callable $callback, int $page = 1): string
    {
        global $wp_query, $more;

        $props = ['is_singular', 'is_single', 'is_archive', 'is_home', 'is_search', 'is_feed', 'queried_object', 'queried_object_id'];
        $saved = [];

        foreach ($props as $prop) {
            $saved[$prop] = $wp_query->$prop;
        }

        $savedPage = $wp_query->get('page');
        $savedPost = $GLOBALS['post'] ?? null;
        $savedMore = $more;

        $wp_query->is_singular = $singular;
        $wp_query->is_single = $singular;
        $wp_query->is_archive = !$singular;
        $wp_query->is_home = false;
        $wp_query->is_search = false;
        $wp_query->is_feed = false;
        $wp_query->queried_object = $post;
        $wp_query->queried_object_id = $post->ID;
        $wp_query->set('page', $page);

        $GLOBALS['post'] = $post;
        setup_postdata($post);
        // Na detailu WordPress nastavuje $more = 1, v archivu 0.
        $more = $singular ? 1 : 0;

        try {
            return $callback();
        } finally {
            foreach ($saved as $prop => $value) {
                $wp_query->$prop = $value;
            }

            $wp_query->set('page', $savedPage);
            $GLOBALS['post'] = $savedPost;
            $more = $savedMore;
            wp_reset_postdata();
        }
    }

    #[Test]
    public function moreTagOnDetailRendersWholeContent(): void
    {
        $post = $this->createPost("**Uvod**\n\n<!--more-->\n\n**Konec**");

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('<strong>Uvod</strong>', $html);
        self::assertStringContainsString('<strong>Konec</strong>', $html);
        self::assertStringNotContainsString('**', $html);
    }

    #[Test]
    public function moreTagInArchiveGivesExcerptWithoutTexySyntax(): void
    {
        $post = $this->createPost("**Uvod**\n\n<!--more-->\n\n**Konec**");

        $html = $this->inQuery($post, false, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('**', $html);
    }

    #[Test]
    public function secondPageOfMultipagePostIsRendered(): void
    {
        $post = $this->createPost("**Prvni**\n<!--nextpage-->\n**Druha**");

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()), 2);

        self::assertStringContainsString('<strong>Druha</strong>', $html);
        self::assertStringNotContainsString('Prvni', $html);
    }

    #[Test]
    public function noteaserHidesTeaserAndRendersBody(): void
    {
        $post = $this->createPost("**Teaser**\n<!--more-->\n<!--noteaser-->\n**Telo**");

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('<strong>Telo</strong>', $html);
        self::assertStringNotContainsString('Teaser', $html);
    }

    #[Test]
    public function automaticExcerptWithShortcodeHasNoTexySyntaxNorShortcode(): void
    {
        add_shortcode('wp_texy_test', static fn (): string => 'X');
        $post = $this->createPost('**Uvod** [wp_texy_test] a konec.');

        try {
            $excerpt = $this->inQuery($post, false, static fn (): string => wp_trim_excerpt('', $post));
        } finally {
            remove_shortcode('wp_texy_test');
        }

        self::assertStringContainsString('Uvod', $excerpt);
        self::assertStringNotContainsString('**', $excerpt);
        self::assertStringNotContainsString('wp_texy_test', $excerpt);
    }

    #[Test]
    public function foreignStringOnTexyPageIsNotRenderedAsTexy(): void
    {
        $post = $this->createPost('**Uvod** odstavec.');

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', '**Cizi** text z widgetu'));

        self::assertStringNotContainsString('<strong>', $html);
        self::assertStringContainsString('**Cizi**', $html);
    }

    #[Test]
    public function singularBlockNextpageMarkersRenderTexyWithoutRawScript(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $post = $this->createRawPost(
            "**Strana** <script>window.__xss=1</script>\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n**Druha**",
            $authorId,
        );

        self::assertStringContainsString('<script>', $post->post_content);

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('<strong>Strana</strong>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<strong>Druha</strong>', $html);
    }

    #[Test]
    public function secondPageWithBlockNextpageMarkersRendersTexy(): void
    {
        $post = $this->createPost("**Prvni**\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n**Druha**");

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()), 2);

        self::assertStringContainsString('<strong>Druha</strong>', $html);
        self::assertStringNotContainsString('Prvni', $html);
    }

    #[Test]
    public function archiveTeaserWithUnclosedHtmlRendersExcerptWithoutScript(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $post = $this->createRawPost(
            "<b>Teaser <script>window.__xss=1</script> **tucny**\n\n<!--more-->\n\nTelo",
            $authorId,
        );

        $html = $this->inQuery($post, false, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<strong>', $html);
    }

    #[Test]
    public function archiveWithCustomMoreLinkRendersExcerpt(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $post = $this->createRawPost(
            "<b>Teaser <script>window.__xss=1</script> **tucny**\n\n<!--more-->\n\nTelo",
            $authorId,
        );

        $filter = static function (string $link): string {
            return '<span class="more-wrap">' . $link . '</span>';
        };

        add_filter('the_content_more_link', $filter);

        try {
            $html = $this->inQuery($post, false, static fn (): string => apply_filters('the_content', get_the_content()));
        } finally {
            remove_filter('the_content_more_link', $filter);
        }

        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function archiveWithMoreBlockMarkersRendersExcerpt(): void
    {
        $post = $this->createPost("**Teaser**\n\n<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->\n\n**Telo**");

        $html = $this->inQuery($post, false, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('**', $html);
    }

    #[Test]
    public function contentPaginationFilterIsRespectedByProvenanceCheck(): void
    {
        $post = $this->createPost('**Puvodni**');
        $postId = $post->ID;

        $filter = static function (array $pages, \WP_Post $filterPost) use ($postId): array {
            if ($filterPost->ID === $postId) {
                $pages[count($pages) - 1] .= "\n\n**Doplneno**";
            }

            return $pages;
        };

        add_filter('content_pagination', $filter, 10, 2);

        try {
            $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()));
        } finally {
            remove_filter('content_pagination', $filter, 10);
        }

        self::assertStringContainsString('<strong>Puvodni</strong>', $html);
        self::assertStringContainsString('<strong>Doplneno</strong>', $html);
    }

    #[Test]
    public function automaticExcerptWithBlockMarkupRemainsSafe(): void
    {
        $post = $this->createPost("**Uvod**\n\n<!-- wp:paragraph --><p>Text odstavce</p><!-- /wp:paragraph -->");

        $excerpt = $this->inQuery($post, false, static fn (): string => wp_trim_excerpt('', $post));

        self::assertStringContainsString('Uvod', $excerpt);
        self::assertStringNotContainsString('**', $excerpt);
    }

    #[Test]
    public function foreignScriptedContentIsSanitizedNotRendered(): void
    {
        $post = $this->createPost('Text');

        $html = $this->inQuery(
            $post,
            true,
            static fn (): string => apply_filters('the_content', '<div class="widget"><script>alert(1)</script>**Cizi**</div>'),
        );

        self::assertStringContainsString('<div class="widget">', $html);
        self::assertStringContainsString('**Cizi**', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<strong>Cizi</strong>', $html);
    }

    #[Test]
    public function legitimateHtmlInMatchedTexyContentIsPreserved(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $post = $this->createRawPost('<div>**Tucne**</div>', $authorId);

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('<div>', $html);
        self::assertStringContainsString('<strong>Tucne</strong>', $html);
    }

    #[Test]
    public function authorRawHtmlAttributesRespectPolicy(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $post = $this->createRawPost(
            '<div class="x" id="y" style="color:red" title="t">'
            . '<video poster="javascript:alert(1)"></video>'
            . '<img src="https://example.com/x.png" longdesc="javascript:alert(1)">'
            . '</div>',
            $authorId,
        );

        $html = $this->inQuery($post, true, static fn (): string => apply_filters('the_content', get_the_content()));

        self::assertStringContainsString('title="t"', $html);
        self::assertStringContainsString('src="https://example.com/x.png"', $html);
        self::assertStringNotContainsString('class="x"', $html);
        self::assertStringNotContainsString('id="y"', $html);
        self::assertStringNotContainsString('style="color:red"', $html);
        self::assertStringNotContainsString('poster=', $html);
        self::assertStringNotContainsString('longdesc=', $html);
        self::assertStringNotContainsString('javascript:', $html);
    }

    #[Test]
    public function untrustedTexySaveKeepsExcerptUnderKses(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $post = $this->createPost('Text', ['post_author' => $authorId]);
        $oldUser = get_current_user_id();
        $oldPost = $_POST;

        self::assertFalse(user_can($authorId, 'unfiltered_html'));
        self::assertSame($authorId, (int) $post->post_author);
        self::assertTrue(user_can($authorId, 'edit_post', $post->ID));

        wp_set_current_user($authorId);
        kses_init();
        $_POST = [
            '_wp_texy' => '1',
            'post_ID' => (string) $post->ID,
            'wp_texy_nonce' => wp_create_nonce('wp_texy_save_' . $post->ID),
        ];

        try {
            Plugin::instance()->maybeDisableKses();

            self::assertNotFalse(has_filter('content_save_pre', 'wp_filter_post_kses'));
            self::assertNotFalse(has_filter('excerpt_save_pre', 'wp_filter_post_kses'));

            $result = wp_update_post([
                'ID' => $post->ID,
                'post_content' => wp_slash('<script>window.__audit_content=1</script>'),
                'post_excerpt' => wp_slash('<script>window.__audit_excerpt=1</script>'),
            ], true);

            self::assertNotInstanceOf(\WP_Error::class, $result);

            $updated = get_post($post->ID);
            self::assertInstanceOf(\WP_Post::class, $updated);
            self::assertStringContainsString('<script>', $updated->post_content_filtered);
            self::assertStringNotContainsString('<script>', $updated->post_content);
            self::assertStringNotContainsString('<script>', $updated->post_excerpt);

            // Jiný příspěvek uložený v témže požadavku dál prochází KSES.
            $other = $this->createPost(wp_slash('<script>window.__audit_other=1</script>'), [
                'post_author' => $authorId,
            ]);
            self::assertStringNotContainsString('<script>', $other->post_content);
        } finally {
            $_POST = $oldPost;
            wp_set_current_user($oldUser);
            Plugin::instance()->maybeDisableKses();
            kses_init();
        }
    }

    /**
     * Regrese scoped KSES bypassu: revizi ukládá core přes wp_insert_post
     * s jiným ID než rodičovský příspěvek, takže podmínka na shodu ID
     * bypassu neprojde a zdroj projde KSES. Obnovení takové revize pak
     * poškodí ukázky HTML kódu. Poslední revize se musí rovnat uloženému
     * zdroji příspěvku.
     */
    #[Test]
    public function latestRevisionKeepsTexySourceWithHtmlCodeSample(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $post = $this->createPost('Puvodni text', ['post_author' => $authorId]);
        $source = "**Ukazka**\n\n/--code html\n<script>alert(1)</script>\n\\--";

        $saved = $this->beginTexySaveRequest($authorId, $post);

        try {
            $result = wp_update_post([
                'ID' => $post->ID,
                'post_content' => wp_slash($source),
            ], true);

            self::assertNotInstanceOf(\WP_Error::class, $result);

            $updated = get_post($post->ID);
            self::assertInstanceOf(\WP_Post::class, $updated);
            // Zdroj je celý ve filtered poli, post_content je bezpečné HTML.
            self::assertSame($source, $updated->post_content_filtered);
            self::assertStringNotContainsString('<script>', $updated->post_content);

            $revisions = wp_get_post_revisions($post->ID);
            self::assertNotEmpty($revisions, 'Uložení mělo vytvořit revizi.');

            $latest = reset($revisions);
            self::assertInstanceOf(\WP_Post::class, $latest);
            self::assertSame($updated->post_content_filtered, $latest->post_content_filtered);
            self::assertStringNotContainsString('<script>', $latest->post_content);
        } finally {
            $this->endTexySaveRequest($saved);
        }
    }

    /**
     * Regrese scoped KSES bypassu: autosave ukládá core jako revizi
     * s jiným ID než rodičovský příspěvek, takže zdroj projde KSES a
     * náhled publikovaného příspěvku ukazuje ukázku kódu bez HTML.
     */
    #[Test]
    public function autosavePreviewKeepsHtmlCodeSample(): void
    {
        global $wp_query;

        $authorId = $this->createUntrustedAuthor();
        $post = $this->createPost('Publikovany text', ['post_author' => $authorId]);
        $source = "**Ukazka**\n\n/--code html\n<script>alert(1)</script>\n\\--";

        $saved = $this->beginTexySaveRequest($authorId, $post);
        $oldGet = $_GET;
        $oldIsPreview = $wp_query->is_preview;

        try {
            require_once ABSPATH . 'wp-admin/includes/post.php';

            // wp_create_post_autosave() čeká data ve tvaru $_POST formuláře.
            $autosaveId = wp_create_post_autosave([
                'post_ID' => $post->ID,
                'post_type' => 'post',
                'post_author' => $authorId,
                'post_title' => $post->post_title,
                'content' => wp_slash($source),
                'excerpt' => '',
            ]);

            self::assertIsInt($autosaveId);
            self::assertGreaterThan(0, $autosaveId);

            $autosave = wp_get_post_autosave($post->ID, $authorId);
            self::assertInstanceOf(\WP_Post::class, $autosave);
            self::assertSame($source, $autosave->post_content_filtered);
            self::assertStringNotContainsString('<script>', $autosave->post_content);

            // Náhled jako v core: the_preview nahradí obsah autosavem.
            $_GET = [
                'preview_id' => (string) $post->ID,
                'preview_nonce' => wp_create_nonce('post_preview_' . $post->ID),
            ];
            $wp_query->is_preview = true;
            // Core registruje _set_preview na the_preview až v _show_post_preview
            // (init), podle preview_id/preview_nonce v $_GET.
            _show_post_preview();

            $previewPost = apply_filters('the_preview', get_post($post->ID));
            self::assertInstanceOf(\WP_Post::class, $previewPost);
            self::assertStringNotContainsString('<script>', $previewPost->post_content);

            $html = $this->inQuery(
                $previewPost,
                true,
                static fn (): string => apply_filters('the_content', get_the_content()),
            );

            self::assertStringContainsString('&lt;script&gt;', $html);
        } finally {
            $_GET = $oldGet;
            $wp_query->is_preview = $oldIsPreview;
            remove_filter('the_preview', '_set_preview');
            $this->endTexySaveRequest($saved);
        }
    }

    #[Test]
    public function explicitExcerptIsSanitizedForReadAndEmbed(): void
    {
        $authorId = $this->createUntrustedAuthor();
        $hadExcerptKses = has_filter('excerpt_save_pre', 'wp_filter_post_kses') !== false;

        if ($hadExcerptKses) {
            remove_filter('excerpt_save_pre', 'wp_filter_post_kses');
        }

        try {
            $post = $this->createPost('Text', [
                'post_author' => $authorId,
                'post_excerpt' => '<script>window.__audit_embed=1</script>',
            ]);
        } finally {
            if ($hadExcerptKses) {
                add_filter('excerpt_save_pre', 'wp_filter_post_kses');
            }
        }

        self::assertStringContainsString('<script>', $post->post_excerpt);

        $read = $this->inQuery($post, true, static fn (): string => get_the_excerpt());
        $embed = $this->inQuery($post, true, static function (): string {
            ob_start();
            the_excerpt_embed();

            return (string) ob_get_clean();
        });

        self::assertStringNotContainsString('<script>', $read);
        self::assertStringNotContainsString('<script>', $embed);
    }
}
