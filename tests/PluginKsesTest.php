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

        // KSES se neodstraňuje; bypass běží přes wp_insert_post_data.
        self::assertSame([], \WpTexyStubs::$removedFilters);
        self::assertArrayHasKey('wp_insert_post_data', \WpTexyStubs::$filters);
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

        $source = "Kod <script>alert(1)</script>\n\\--";
        $data = ['post_content' => 'Kod alert(1)'];
        // Ověřený příspěvek dostane zdroj zpět, jiný příspěvek v témže
        // požadavku zůstává po KSES.
        $restored = $this->plugin->filterInsertPostData(
            $data,
            ['ID' => 10],
            ['post_content' => addslashes($source)],
            true,
        );
        // $data je ve filtru slashované, core ho po filtru unslashuje;
        // obnovený zdroj proto musí zůstat slashovaný, jinak core
        // druhé unslashování smaže skutečné zpětné lomítko (\--).
        self::assertSame(addslashes($source), $restored['post_content_filtered']);
        self::assertStringNotContainsString('<script>', $restored['post_content']);
        self::assertSame(
            $data,
            $this->plugin->filterInsertPostData(
                $data,
                ['ID' => 11],
                ['post_content' => addslashes($source)],
                true,
            ),
        );
        self::assertSame(
            $data,
            $this->plugin->filterInsertPostData($data, [], ['post_content' => $source], false),
        );
    }

    #[Test]
    public function ksesBypassCoversRevisionAndAutosaveOfVerifiedPostOnly(): void
    {
        $this->post('post');
        $_POST = [
            '_wp_texy' => '1',
            'wp_texy_nonce' => 'nonce',
            'post_ID' => '10',
            'post_type' => 'post',
        ];

        $this->plugin->maybeDisableKses();

        $source = "Kod <script>alert(1)</script>\n\\--";
        $data = [
            'post_content' => 'Kod alert(1)',
            'post_type' => 'revision',
            'post_parent' => 10,
        ];

        // Revize/autosave ověřeného příspěvku (jiné ID, rodič v post_parent)
        // drží zdroj celý.
        $restored = $this->plugin->filterInsertPostData(
            $data,
            ['ID' => 0, 'post_type' => 'revision', 'post_parent' => 10],
            ['post_content' => addslashes($source)],
            false,
        );
        // $data je ve filtru slashované, core ho po filtru unslashuje;
        // obnovený zdroj proto musí zůstat slashovaný, jinak core
        // druhé unslashování smaže skutečné zpětné lomítko (\--).
        self::assertSame(addslashes($source), $restored['post_content_filtered']);
        self::assertStringNotContainsString('<script>', $restored['post_content']);

        // Revize cizího příspěvku bypass nedostane.
        $foreign = $data;
        $foreign['post_parent'] = 11;
        self::assertSame(
            $foreign,
            $this->plugin->filterInsertPostData(
                $foreign,
                ['ID' => 0, 'post_type' => 'revision', 'post_parent' => 11],
                ['post_content' => addslashes($source)],
                false,
            ),
        );

        // Běžný příspěvek s post_parent ověřeného ID také ne.
        $child = $data;
        $child['post_type'] = 'post';
        self::assertSame(
            $child,
            $this->plugin->filterInsertPostData(
                $child,
                ['ID' => 12, 'post_type' => 'post', 'post_parent' => 10],
                ['post_content' => addslashes($source)],
                false,
            ),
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
