<?php

declare(strict_types=1);

namespace WpTexy\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
    }

    private function createPost(string $content): \WP_Post
    {
        $postId = wp_insert_post([
            'post_title' => 'WP Texy pipeline',
            'post_content' => wp_slash($content),
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => 1,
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
}
