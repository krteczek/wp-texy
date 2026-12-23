<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Compat\Requirements;

final class RequirementsTest extends TestCase
{
    private mixed $originalVersion;

    private bool $hadVersion;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        $this->hadVersion = array_key_exists('wp_version', $GLOBALS);
        $this->originalVersion = $GLOBALS['wp_version'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->hadVersion) {
            $GLOBALS['wp_version'] = $this->originalVersion;
        } else {
            unset($GLOBALS['wp_version']);
        }
    }

    private function pluginDir(): string
    {
        return dirname(__DIR__) . '/';
    }

    /**
     * @return list<array{string}>
     */
    public static function unsupportedVersions(): array
    {
        return [
            ['6.9.4'],
            ['6.5'],
            ['6.9-RC3'],
            ['5.8'],
            ['8.0'],
        ];
    }

    /**
     * @return list<array{string}>
     */
    public static function supportedVersions(): array
    {
        return [
            ['7.0'],
            ['7.0.1'],
            ['7.1-beta2'],
            ['7.0-RC1'],
            ['7.2'],
        ];
    }

    #[Test]
    #[DataProvider('unsupportedVersions')]
    public function unsupportedWordPressIsRejected(string $version): void
    {
        $GLOBALS['wp_version'] = $version;

        self::assertSame(Requirements::PROBLEM_WP, Requirements::check($this->pluginDir()));
    }

    #[Test]
    #[DataProvider('supportedVersions')]
    public function wordPressSevenIsAccepted(string $version): void
    {
        $GLOBALS['wp_version'] = $version;

        self::assertNull(Requirements::check($this->pluginDir()));
    }

    #[Test]
    public function missingMbstringIsRejected(): void
    {
        $GLOBALS['wp_version'] = '7.2';

        // Texy vyžaduje ext-mbstring a ZIP nese vendor, takže Composer
        // na cílovém serveru nic nezkontroluje.
        self::assertSame(
            Requirements::PROBLEM_MBSTRING,
            Requirements::check($this->pluginDir(), static fn (string $ext): bool => $ext !== 'mbstring'),
        );
        self::assertNull(
            Requirements::check($this->pluginDir(), static fn (string $ext): bool => true),
        );
    }

    #[Test]
    public function unknownWordPressVersionIsRejected(): void
    {
        unset($GLOBALS['wp_version']);

        self::assertSame(Requirements::PROBLEM_WP, Requirements::check($this->pluginDir()));
    }

    #[Test]
    public function preReleaseSuffixIsIgnoredWhenComparing(): void
    {
        $GLOBALS['wp_version'] = '7.1-beta2';

        self::assertSame('7.1', Requirements::wordPressVersion());
    }

    private function texyPost(): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = 10;
        \WpTexyStubs::$post = $post;
        \WpTexyStubs::$meta[10]['_wp_texy'] = 1;

        return $post;
    }

    #[Test]
    public function emergencySanitizerIsRegisteredForContentAndExcerpt(): void
    {
        Requirements::registerEmergencySanitizer();

        self::assertArrayHasKey('the_content', \WpTexyStubs::$filters);
        self::assertArrayHasKey('the_content_feed', \WpTexyStubs::$filters);
        self::assertArrayHasKey('get_the_excerpt', \WpTexyStubs::$filters);
        self::assertArrayHasKey('the_excerpt_rss', \WpTexyStubs::$filters);
        self::assertArrayHasKey('comment_text', \WpTexyStubs::$filters);
        self::assertArrayHasKey('term_description', \WpTexyStubs::$filters);
    }

    #[Test]
    public function emergencyCommentEscapesHtmlWhenCommentsEnabled(): void
    {
        \WpTexyStubs::$options['wp_texy_settings'] = ['comments' => true];

        $html = Requirements::emergencyComment('<script>alert(1)</script>**ahoj**');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('**ahoj**', $html);
    }

    #[Test]
    public function emergencyTermDescriptionEscapesHtmlWhenTermsEnabled(): void
    {
        \WpTexyStubs::$options['wp_texy_settings'] = ['terms' => true];

        $html = Requirements::emergencyTermDescription('<img src=x onerror=alert(1)>Popis');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('Popis', $html);
    }

    #[Test]
    public function emergencyGuestContentIsUntouchedWhenDisabled(): void
    {
        // Bez zapnutých Texy komentářů/termínů platí běžné chování WP.
        $content = '<p>Text</p>';

        self::assertSame($content, Requirements::emergencyComment($content));
        self::assertSame($content, Requirements::emergencyTermDescription($content));
    }

    #[Test]
    public function emergencyContentSanitizesTexyPost(): void
    {
        $this->texyPost();

        $html = Requirements::emergencyContent('<script>alert(1)</script><p>Text</p>');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('<p>Text</p>', $html);
    }

    #[Test]
    public function emergencyContentLeavesNonTexyPostAlone(): void
    {
        $post = new \WP_Post();
        $post->ID = 11;
        \WpTexyStubs::$post = $post;

        $content = '<p>Bez znacky</p>';

        self::assertSame($content, Requirements::emergencyContent($content));
    }

    #[Test]
    public function emergencyExcerptSanitizesTexyPost(): void
    {
        $post = $this->texyPost();

        $excerpt = Requirements::emergencyExcerpt('<script>alert(1)</script>Text', $post);

        self::assertStringNotContainsString('<script>', $excerpt);
        self::assertStringContainsString('Text', $excerpt);
    }

    #[Test]
    public function emergencyContentKeepsPasswordForm(): void
    {
        $this->texyPost();
        \WpTexyStubs::$passwordRequired = true;

        $form = '<form class="post-password-form"><input type="password"></form>';

        self::assertSame($form, Requirements::emergencyContent($form));
    }
}
