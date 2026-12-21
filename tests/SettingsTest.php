<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Settings;

final class SettingsTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
    }

    #[Test]
    public function defaultsAreUsedWhenNothingIsStored(): void
    {
        $settings = new Settings();

        self::assertSame(['post', 'page'], $settings->postTypes());
        self::assertSame(2, $settings->get('heading_top'));
        self::assertSame(55, $settings->get('excerpt_words'));
        self::assertTrue($settings->get('typography'));
        self::assertFalse($settings->get('comments'));
        self::assertTrue($settings->get('terms'));
        self::assertTrue($settings->get('hyphenation'));
    }

    #[Test]
    public function commentsAndTermsCanBeToggledSeparately(): void
    {
        $settings = new Settings();
        $settings->update(['comments' => true, 'terms' => false]);

        self::assertTrue($settings->get('comments'));
        self::assertFalse($settings->get('terms'));
    }

    #[Test]
    public function onlyDifferencesFromDefaultsAreStored(): void
    {
        $settings = new Settings();
        $settings->update(['heading_top' => 3]);

        $stored = get_option(Settings::OPTION);

        self::assertIsArray($stored);
        self::assertSame(['heading_top' => 3], $stored);
        self::assertSame(3, $settings->get('heading_top'));
        self::assertSame(55, $settings->get('excerpt_words'));
    }

    #[Test]
    public function postTypesAreSanitized(): void
    {
        $settings = new Settings();
        $settings->update(['post_types' => ['post', 'page', 'bad type!', 42]]);

        self::assertSame(['post', 'page'], $settings->postTypes());
    }

    #[Test]
    public function emptyPostTypesFallBackToDefault(): void
    {
        $settings = new Settings();
        $settings->update(['post_types' => []]);

        self::assertSame(['post', 'page'], $settings->postTypes());
    }

    #[Test]
    public function numericValuesAreClamped(): void
    {
        $settings = new Settings();
        $settings->update(['heading_top' => 99, 'excerpt_words' => 0]);

        self::assertSame(6, $settings->get('heading_top'));
        self::assertSame(1, $settings->get('excerpt_words'));
    }

    #[Test]
    public function resetRemovesStoredDifferences(): void
    {
        $settings = new Settings();
        $settings->update(['heading_top' => 4]);
        $settings->reset();

        self::assertSame(2, $settings->get('heading_top'));
        self::assertFalse(get_option(Settings::OPTION));
    }

    #[Test]
    public function exportContainsAllValues(): void
    {
        $json = (new Settings())->export();

        self::assertIsString($json);
        self::assertStringContainsString('"heading_top": 2', $json);
        self::assertStringContainsString('"post_types"', $json);
    }

    #[Test]
    public function importAcceptsValidJson(): void
    {
        $settings = new Settings();
        $settings->import('{"heading_top": 5, "post_types": ["page"]}');

        self::assertSame(5, $settings->get('heading_top'));
        self::assertSame(['page'], $settings->postTypes());
    }

    #[Test]
    public function importRejectsInvalidJson(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Settings())->import('neni json');
    }

    #[Test]
    public function booleanValuesFromImportAreNormalized(): void
    {
        $settings = new Settings();
        $settings->import('{"typography": 0, "hyphenation": "false"}');

        self::assertFalse($settings->get('typography'));
        self::assertFalse($settings->get('hyphenation'));
    }

    #[Test]
    public function renderConfigReflectsSettings(): void
    {
        $settings = new Settings();
        $settings->update(['heading_top' => 3, 'typography' => false, 'hyphenation' => false]);

        $config = $settings->renderConfig();

        self::assertSame(3, $config->headingTop);
        self::assertFalse($config->typography);
        self::assertFalse($config->hyphenation);
    }
}
