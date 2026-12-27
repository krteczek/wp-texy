<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;

final class EditorSettingsTest extends TestCase
{
    private Plugin $plugin;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        $this->plugin = Plugin::instance();
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        return [
            'tinymce' => true,
            'quicktags' => true,
            'media_buttons' => true,
        ];
    }

    #[Test]
    public function contentEditorOnTexyTypeIsPlainTextarea(): void
    {
        \WpTexyStubs::$screen = (object) ['post_type' => 'post'];

        $settings = $this->plugin->texyEditorSettings($this->defaults(), 'content');

        self::assertFalse($settings['tinymce']);
        self::assertFalse($settings['quicktags']);
        self::assertFalse($settings['media_buttons']);
    }

    #[Test]
    public function contentEditorOnOtherTypeKeepsClassicEditor(): void
    {
        \WpTexyStubs::$screen = (object) ['post_type' => 'product'];

        $settings = $this->plugin->texyEditorSettings($this->defaults(), 'content');

        self::assertSame($this->defaults(), $settings);
    }

    #[Test]
    public function otherEditorsKeepTheirSettings(): void
    {
        \WpTexyStubs::$screen = (object) ['post_type' => 'post'];

        $settings = $this->plugin->texyEditorSettings($this->defaults(), 'excerpt');

        self::assertSame($this->defaults(), $settings);
    }

    #[Test]
    public function withoutScreenNothingChanges(): void
    {
        $settings = $this->plugin->texyEditorSettings($this->defaults(), 'content');

        self::assertSame($this->defaults(), $settings);
    }

    #[Test]
    public function commentEditorLosesHtmlQuicktagsWhenTexyCommentsEnabled(): void
    {
        \WpTexyStubs::$screen = (object) ['id' => 'comment', 'base' => 'comment', 'post_type' => ''];
        $this->plugin->settings()->update(['comments' => true]);

        try {
            $settings = $this->plugin->texyEditorSettings(
                ['tinymce' => false, 'quicktags' => ['buttons' => 'strong,em,link'], 'media_buttons' => false],
                'content',
            );

            self::assertFalse($settings['quicktags']);
        } finally {
            $this->plugin->settings()->reset();
        }
    }

    #[Test]
    public function commentEditorKeepsQuicktagsWhenTexyCommentsDisabled(): void
    {
        \WpTexyStubs::$screen = (object) ['id' => 'comment', 'base' => 'comment', 'post_type' => ''];

        $settings = $this->plugin->texyEditorSettings($this->defaults(), 'content');

        self::assertSame($this->defaults(), $settings);
    }

    #[Test]
    public function adminCommentReplyLosesHtmlQuicktagsWhenTexyCommentsEnabled(): void
    {
        $this->plugin->settings()->update(['comments' => true]);

        try {
            $settings = $this->plugin->texyEditorSettings($this->defaults(), 'replycontent');

            self::assertFalse($settings['quicktags']);
            self::assertFalse($settings['tinymce']);
            self::assertFalse($settings['media_buttons']);
        } finally {
            $this->plugin->settings()->reset();
        }
    }

    #[Test]
    public function adminCommentReplyKeepsQuicktagsWhenTexyCommentsDisabled(): void
    {
        $settings = $this->plugin->texyEditorSettings($this->defaults(), 'replycontent');

        self::assertSame($this->defaults(), $settings);
    }

    #[Test]
    public function richEditIsDisabledOnTexyScreen(): void
    {
        \WpTexyStubs::$screen = (object) ['post_type' => 'post'];

        self::assertFalse($this->plugin->disableRichEdit(true));
    }

    #[Test]
    public function richEditIsKeptElsewhere(): void
    {
        \WpTexyStubs::$screen = (object) ['post_type' => 'product'];

        self::assertTrue($this->plugin->disableRichEdit(true));
    }

    #[Test]
    public function settingsCanChangeTexyTypes(): void
    {
        \WpTexyStubs::$screen = (object) ['post_type' => 'product'];

        $plugin = $this->plugin;
        $plugin->settings()->update(['post_types' => ['post', 'product']]);

        $settings = $plugin->texyEditorSettings($this->defaults(), 'content');

        self::assertFalse($settings['quicktags']);

        $plugin->settings()->reset();
    }
}
