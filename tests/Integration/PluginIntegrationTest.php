<?php

declare(strict_types=1);

namespace WpTexy\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;

/**
 * Integrační testy proti reálnému WordPressu.
 *
 * Vyžadují WP_LOAD_PATH; bez něj se testy přeskočí.
 */
final class PluginIntegrationTest extends TestCase
{
    /** @var list<int> */
    private array $postIds = [];

    protected function setUp(): void
    {
        if (!defined('WP_TEXY_INTEGRATION_AVAILABLE') || WP_TEXY_INTEGRATION_AVAILABLE !== true) {
            self::markTestSkipped('Set WP_LOAD_PATH to a wp-load.php to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->postIds as $postId) {
            wp_delete_post($postId, true);
        }

        $this->postIds = [];
    }

    /**
     * @param array<string, mixed> $args
     */
    private function createPost(string $content, array $args = []): int
    {
        $postId = wp_insert_post([
            'post_title' => 'WP Texy integration',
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

        return (int) $postId;
    }

    #[Test]
    public function pluginApiIsAvailable(): void
    {
        self::assertTrue(function_exists('wp_texy_policy'));
        self::assertTrue(function_exists('wp_texy_render'));
        self::assertTrue(function_exists('wp_texy_config'));
    }

    #[Test]
    public function texyPostRendersThroughTheContentFilter(): void
    {
        $postId = $this->createPost('**ahoj**');
        $post = get_post($postId);

        self::assertInstanceOf(\WP_Post::class, $post);

        $GLOBALS['post'] = $post;
        setup_postdata($post);

        $html = apply_filters('the_content', $post->post_content);

        wp_reset_postdata();

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
    }

    #[Test]
    public function passwordProtectedPostDoesNotLeakContent(): void
    {
        $postId = $this->createPost('TAJNY OBSAH', ['post_password' => 'secret']);
        $post = get_post($postId);

        self::assertInstanceOf(\WP_Post::class, $post);

        $GLOBALS['post'] = $post;
        setup_postdata($post);

        $content = apply_filters('the_content', get_the_content());

        wp_reset_postdata();

        self::assertStringNotContainsString('TAJNY OBSAH', $content);
        self::assertStringContainsString('post-password-form', $content);
    }

    #[Test]
    public function cacheKeepsBackslashes(): void
    {
        $source = 'C:\\Users\\foo a \\d+';
        $postId = $this->createPost($source);

        Plugin::instance()->ensurePolicy($postId);

        $cached = get_post_meta($postId, '_wp_texy_html', true);

        self::assertIsString($cached);
        self::assertStringContainsString('C:\\Users\\foo', $cached);
    }

    #[Test]
    public function configReportsPostSnapshot(): void
    {
        $postId = $this->createPost('**ahoj**');

        Plugin::instance()->ensurePolicy($postId);

        $config = wp_texy_config(['post_id' => $postId]);

        self::assertTrue($config['is_texy']);
        self::assertArrayHasKey('allowed_syntax', $config);
        self::assertArrayHasKey('render_config', $config);
    }
}
