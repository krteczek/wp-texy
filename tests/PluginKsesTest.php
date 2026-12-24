<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;
use WpTexy\PostMeta;

/**
 * KSES se smí vypnout jen pro obsah Texy příspěvku, který se opravdu ukládá.
 * Excerpt zůstává pod KSES kvůli bezpečnému čtení v embedu a API.
 */
final class PluginKsesTest extends TestCase
{
    private Plugin $plugin;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['edit_posts', 'edit_post'],
        ];
        $this->plugin = Plugin::instance();
        $_POST = [];
        \WpTexyStubs::$removedFilters = [];
    }

    protected function tearDown(): void
    {
        $_POST = [];
        \WpTexyStubs::reset();
    }

    private function post(string $postType, int $id = 10): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_author = 1;
        $post->post_type = $postType;
        \WpTexyStubs::$post = $post;

        return $post;
    }

    #[Test]
    public function ksesIsNotDisabledForNonTexyPostType(): void
    {
        $this->post('product');
        $_POST = [
            '_wp_texy' => '1',
            'wp_texy_nonce' => 'nonce',
            'post_ID' => '10',
            'post_type' => 'product',
        ];

        $this->plugin->maybeDisableKses();

        self::assertSame([], \WpTexyStubs::$removedFilters);
    }

    #[Test]
    public function ksesIsDisabledOnlyForContentNotExcerpt(): void
    {
        $this->post('post');
        $_POST = [
            '_wp_texy' => '1',
            'wp_texy_nonce' => 'nonce',
            'post_ID' => '10',
            'post_type' => 'post',
        ];

        $this->plugin->maybeDisableKses();

        self::assertContains('content_save_pre', \WpTexyStubs::$removedFilters);
        self::assertNotContains('excerpt_save_pre', \WpTexyStubs::$removedFilters);
    }

    #[Test]
    public function ksesBypassIsScopedToVerifiedPostOnly(): void
    {
        $this->post('post');
        $_POST = [
            '_wp_texy' => '1',
            'wp_texy_nonce' => 'nonce',
            'post_ID' => '10',
            'post_type' => 'post',
        ];

        $this->plugin->maybeDisableKses();

        $source = 'Kod <script>alert(1)</script>';
        // Ověřený příspěvek projde beze změny, jiný příspěvek v témže
        // požadavku dál prochází KSES.
        self::assertSame($source, $this->plugin->filterContentSavePre($source, ['ID' => 10]));
        self::assertStringNotContainsString(
            '<script>',
            $this->plugin->filterContentSavePre($source, ['ID' => 11]),
        );
        self::assertStringNotContainsString(
            '<script>',
            $this->plugin->filterContentSavePre($source, []),
        );
    }

    #[Test]
    public function invalidNonceDoesNotDisableKses(): void
    {
        $this->post('post');
        \WpTexyStubs::$nonceValid = false;
        $_POST = [
            '_wp_texy' => '1',
            'wp_texy_nonce' => 'nonce',
            'post_ID' => '10',
            'post_type' => 'post',
        ];

        $this->plugin->maybeDisableKses();

        self::assertSame([], \WpTexyStubs::$removedFilters);
    }

    #[Test]
    public function nonceIsBoundToPostId(): void
    {
        $this->post('post');
        $_POST = [
            '_wp_texy' => '1',
            'wp_texy_nonce' => 'nonce',
            'post_ID' => '10',
        ];

        $this->plugin->maybeDisableKses();

        self::assertSame(['wp_texy_save_10'], \WpTexyStubs::$nonceActions);
    }

    #[Test]
    public function saveMetaBoxUsesPostScopedNonce(): void
    {
        $post = $this->post('post');
        $post->post_status = 'publish';
        $_POST = [
            '_wp_texy' => '1',
            'wp_texy_nonce' => 'nonce',
        ];

        $this->plugin->saveMetaBox(10, $post, true);

        self::assertSame(['wp_texy_save_10'], \WpTexyStubs::$nonceActions);
        self::assertTrue(PostMeta::isTexy(10));
    }
}
