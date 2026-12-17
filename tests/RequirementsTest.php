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
            ['8.0'],
        ];
    }

    #[Test]
    #[DataProvider('unsupportedVersions')]
    public function olderWordPressIsRejected(string $version): void
    {
        $GLOBALS['wp_version'] = $version;

        self::assertSame(Requirements::PROBLEM_WP, Requirements::check($this->pluginDir()));
    }

    #[Test]
    #[DataProvider('supportedVersions')]
    public function wordPressSevenAndNewerIsAccepted(string $version): void
    {
        $GLOBALS['wp_version'] = $version;

        self::assertNull(Requirements::check($this->pluginDir()));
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
}
