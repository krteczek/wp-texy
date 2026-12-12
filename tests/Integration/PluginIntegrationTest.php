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

    #[Test]
    public function commentsAndTermsAreRenderedWithoutDoubleFormatting(): void
    {
        $postId = $this->createPost('Text');
        $commentId = (int) wp_insert_comment([
            'comment_post_ID' => $postId,
            'comment_author' => 'Tester',
            'comment_author_email' => 'tester@example.com',
            'comment_content' => "**ahoj**\n\nsvete",
            'comment_approved' => 1,
        ]);

        $term = wp_insert_term('WP Texy integration term', 'category', [
            'description' => "**ahoj**\n\nsvete",
        ]);

        self::assertFalse(is_wp_error($term));

        $termId = (int) $term['term_id'];
        $settingsFilter = static fn (): array => ['comments' => true, 'terms' => true];
        add_filter('pre_option_wp_texy_settings', $settingsFilter);

        try {
            ob_start();
            comment_text($commentId);
            $commentHtml = (string) ob_get_clean();
            $termHtml = term_description($termId, 'category');
        } finally {
            remove_filter('pre_option_wp_texy_settings', $settingsFilter);
            wp_delete_comment($commentId, true);
            wp_delete_term($termId, 'category');
        }

        self::assertStringContainsString('<strong>ahoj</strong>', $commentHtml);
        self::assertStringNotContainsString('<br', $commentHtml);
        self::assertSame(2, substr_count($commentHtml, '<p>'));

        self::assertStringContainsString('<strong>ahoj</strong>', $termHtml);
        self::assertStringNotContainsString('<br', $termHtml);
        self::assertSame(2, substr_count($termHtml, '<p>'));
    }

    #[Test]
    public function cacheIsNotUsedWhenCustomSyntaxHasNoFingerprint(): void
    {
        $localeFilter = static fn (): string => 'cs_CZ';
        add_filter('locale', $localeFilter);

        try {
            $postId = $this->createPost('"ahoj"');
            $plugin = Plugin::instance();
            $plugin->ensurePolicy($postId);

            $before = get_post_meta($postId, '_wp_texy_html', true);
            self::assertIsString($before);
            self::assertStringContainsString('„ahoj“', $before);

            $post = get_post($postId);
            self::assertInstanceOf(\WP_Post::class, $post);
            $GLOBALS['post'] = $post;

            $registrar = static function (\Texy\Texy $texy): void {
                $texy->config->typography = false;
            };
            $syntaxFilter = static fn (array $registrars): array => [...$registrars, $registrar];
            add_filter('wp_texy_syntaxes', $syntaxFilter);

            try {
                $html = $plugin->filterContent('"ahoj"');
            } finally {
                remove_filter('wp_texy_syntaxes', $syntaxFilter);
            }

            self::assertNotSame($before, $html);
            self::assertStringContainsString('"ahoj"', $html);
            self::assertStringNotContainsString('„ahoj“', $html);
        } finally {
            remove_filter('locale', $localeFilter);
            wp_reset_postdata();
        }
    }

    #[Test]
    public function changingSyntaxFingerprintInvalidatesCache(): void
    {
        $localeFilter = static fn (): string => 'cs_CZ';
        add_filter('locale', $localeFilter);

        $fingerprint = 'v1';
        $renders = 0;

        $registrar = static function (\Texy\Texy $texy) use (&$renders, &$fingerprint): void {
            $renders++;
            $texy->config->typography = $fingerprint === 'v2';
        };
        $syntaxFilter = static fn (array $registrars): array => [...$registrars, $registrar];
        $fingerprintFilter = static function () use (&$fingerprint): string {
            return $fingerprint;
        };

        add_filter('wp_texy_syntaxes', $syntaxFilter);
        add_filter('wp_texy_syntaxes_fingerprint', $fingerprintFilter);

        try {
            $postId = $this->createPost('"ahoj"');
            $plugin = Plugin::instance();

            $post = get_post($postId);
            self::assertInstanceOf(\WP_Post::class, $post);
            $GLOBALS['post'] = $post;

            $first = $plugin->filterContent('"ahoj"');
            self::assertSame(1, $renders);
            self::assertStringNotContainsString('„ahoj“', $first);

            $fingerprintV1 = get_post_meta($postId, '_wp_texy_html_fingerprint', true);
            self::assertIsString($fingerprintV1);

            $second = $plugin->filterContent('"ahoj"');
            self::assertSame(1, $renders);
            self::assertSame($first, $second);

            $fingerprint = 'v2';
            $third = $plugin->filterContent('"ahoj"');

            self::assertSame(2, $renders);
            self::assertStringContainsString('„ahoj“', $third);
            self::assertNotSame($first, $third);

            $fingerprintV2 = get_post_meta($postId, '_wp_texy_html_fingerprint', true);
            self::assertIsString($fingerprintV2);
            self::assertNotSame($fingerprintV1, $fingerprintV2);
        } finally {
            remove_filter('wp_texy_syntaxes', $syntaxFilter);
            remove_filter('wp_texy_syntaxes_fingerprint', $fingerprintFilter);
            remove_filter('locale', $localeFilter);
            wp_reset_postdata();
        }
    }
}
