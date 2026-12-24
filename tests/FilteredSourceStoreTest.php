<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\FilteredSourceStore;
use WpTexy\Plugin;
use WpTexy\PostMeta;

/**
 * Zdroj v post_content_filtered, bezpečné HTML v post_content.
 */
final class FilteredSourceStoreTest extends TestCase
{
    private int $verifiedId = 0;

    private bool $marksTexy = false;

    private FilteredSourceStore $store;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        $_POST = [];
        $this->verifiedId = 0;
        $this->marksTexy = false;
        $this->store = new FilteredSourceStore(
            fn (): int => $this->verifiedId,
            fn (): bool => $this->marksTexy,
            static fn (string $source, int $postId, int $authorId): string => '<p>fallback</p>',
        );
    }

    protected function tearDown(): void
    {
        $_POST = [];
        \WpTexyStubs::reset();
    }

    #[Test]
    public function unverifiedContentEditIsOverwrittenByStoredSource(): void
    {
        PostMeta::set(10, true);

        $data = $this->store->filterInsertPostData(
            ['post_content' => '<p>cizi uprava</p>', 'post_author' => 1],
            ['ID' => 10],
            [
                'post_content' => '<p>cizi uprava</p>',
                'post_content_filtered' => addslashes("Zdroj \\--"),
            ],
            true,
        );

        self::assertSame(addslashes("Zdroj \\--"), $data['post_content_filtered']);
        self::assertSame(addslashes('<p>fallback</p>'), $data['post_content']);
    }

    #[Test]
    public function legacyPostConvertsOnSave(): void
    {
        PostMeta::set(10, true);
        $source = "Stary zdroj <script>alert(1)</script>\n\\--";

        $data = $this->store->filterInsertPostData(
            ['post_content' => 'Stary zdroj alert(1)', 'post_author' => 1],
            ['ID' => 10],
            ['post_content' => addslashes($source), 'post_content_filtered' => ''],
            true,
        );

        self::assertSame(addslashes($source), $data['post_content_filtered']);
        self::assertSame(addslashes('<p>fallback</p>'), $data['post_content']);
    }

    #[Test]
    public function newPostFlaggedThroughMetaInputStoresSource(): void
    {
        $data = $this->store->filterInsertPostData(
            ['post_content' => 'Novy zdroj', 'post_author' => 1],
            ['ID' => 0, 'meta_input' => ['_wp_texy' => 1]],
            ['post_content' => 'Novy zdroj'],
            false,
        );

        self::assertSame('Novy zdroj', $data['post_content_filtered']);
        self::assertSame(addslashes('<p>fallback</p>'), $data['post_content']);
    }

    #[Test]
    public function plainPostIsUntouched(): void
    {
        $data = ['post_content' => '<p>bezny</p>', 'post_content_filtered' => ''];

        self::assertSame($data, $this->store->filterInsertPostData(
            $data,
            ['ID' => 11],
            ['post_content' => '<p>bezny</p>'],
            true,
        ));
    }

    #[Test]
    public function verifiedUncheckClearsFilteredSource(): void
    {
        PostMeta::set(10, true);
        $this->verifiedId = 10;
        $this->marksTexy = false;

        $data = $this->store->filterInsertPostData(
            ['post_content' => 'Zdroj po KSES', 'post_content_filtered' => 'stary zdroj'],
            ['ID' => 10],
            ['post_content' => 'Zdroj po KSES', 'post_content_filtered' => 'stary zdroj'],
            true,
        );

        self::assertSame('', $data['post_content_filtered']);
        self::assertSame('Zdroj po KSES', $data['post_content']);
    }

    #[Test]
    public function revisionFieldDoesNotLeakToPlainPosts(): void
    {
        PostMeta::set(10, true);
        $texy = new \WP_Post();
        $texy->ID = 10;
        $plain = new \WP_Post();
        $plain->ID = 11;

        $fields = $this->store->revisionFields(['post_title' => 'Title'], $texy);
        self::assertArrayHasKey('post_content_filtered', $fields);

        // Core drží výsledek filtru ve statické proměnné a předá ho dál.
        $fields = $this->store->revisionFields($fields, $plain);
        self::assertArrayNotHasKey('post_content_filtered', $fields);
    }

    #[Test]
    public function fallbackHtmlKeepsMoreAndNextpageMarkers(): void
    {
        $post = new \WP_Post();
        $post->ID = 10;
        $post->post_author = 1;
        \WpTexyStubs::$post = $post;
        PostMeta::set(10, true);

        $html = Plugin::instance()->fallbackHtml(
            "Teaser **a**\n\n<!--more-->\n\nBody\n\n<!--nextpage-->\n\nPage2 <script>alert(1)</script>",
            10,
            1,
        );

        self::assertStringContainsString('<!--more-->', $html);
        self::assertStringContainsString('<!--nextpage-->', $html);
        self::assertStringContainsString('<strong>a</strong>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('**a**', $html);
    }
}
