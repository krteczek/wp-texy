<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;
use WpTexy\PostMeta;
use WpTexy\Settings;

/**
 * Komentáře, popisy termínů, RSS výňatky a typografie ve feedech.
 */
final class PluginOtherContentTest extends TestCase
{
    private Plugin $plugin;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['edit_posts'],
        ];
        $this->plugin = Plugin::instance();
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $this->plugin->restoreTypographyFilters();
        $_POST = [];
        \WpTexyStubs::reset();
    }

    private function texyPost(int $id = 10): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_author = 1;
        $post->post_content = 'Prvni odstavec.';
        \WpTexyStubs::$post = $post;

        PostMeta::set($id, true);

        return $post;
    }

    #[Test]
    public function commentsAreUntouchedByDefault(): void
    {
        self::assertSame('**ahoj**', $this->plugin->filterComment('**ahoj**'));
    }

    #[Test]
    public function commentsAreRenderedWhenEnabled(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];

        $html = $this->plugin->filterComment('**ahoj**');

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
    }

    #[Test]
    public function termDescriptionsAreRenderedWhenEnabled(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['terms' => true];

        $html = $this->plugin->filterTermDescription('**ahoj**', 5, 'category');

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
    }

    #[Test]
    public function rssExcerptUsesTexySource(): void
    {
        $post = $this->texyPost();
        $post->post_excerpt = '**ahoj**';

        $html = $this->plugin->filterExcerptRss('fallback');

        self::assertStringStartsWith('<p class="wp-texy-excerpt">', $html);
        self::assertStringContainsString('ahoj', $html);
        self::assertStringNotContainsString('**', $html);
    }

    #[Test]
    public function feedTypographyIsRemovedForOtherContent(): void
    {
        $post = $this->texyPost();
        \WpTexyStubs::$isFeed = true;
        \WpTexyStubs::$isSingular = false;

        $this->plugin->disableTypographyFilters();

        \WpTexyStubs::$wptexturizeCalls = 0;
        \WpTexyStubs::$wpautopCalls = 0;

        PostMeta::set($post->ID, false);
        $html = $this->plugin->filterContent('<p>Text</p>');
        $this->plugin->applyRemovedWpautop($html);

        self::assertSame(1, \WpTexyStubs::$wptexturizeCalls);
        self::assertSame(1, \WpTexyStubs::$wpautopCalls);
    }
}
