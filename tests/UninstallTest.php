<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

if (!defined('WP_UNINSTALL_PLUGIN')) {
    define('WP_UNINSTALL_PLUGIN', 'wp-texy/texy.php');
}

/**
 * Multisite uninstall: site-only aktivace nesmí mazat data jiných webů.
 */
final class UninstallTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
    }

    private function runUninstall(): void
    {
        require dirname(__DIR__) . '/uninstall.php';
    }

    #[Test]
    public function siteOnlyUninstallCleansOnlyCurrentSite(): void
    {
        \WpTexyStubs::$isMultisite = true;
        \WpTexyStubs::$networkActive = false;
        \WpTexyStubs::$siteIds = [1, 2];
        \WpTexyStubs::$options['wp_texy_settings'] = ['post_types' => ['post']];

        $this->runUninstall();

        self::assertSame([], \WpTexyStubs::$switchedSites);
        self::assertArrayNotHasKey('wp_texy_settings', \WpTexyStubs::$options);
    }

    #[Test]
    public function networkUninstallCleansAllSites(): void
    {
        \WpTexyStubs::$isMultisite = true;
        \WpTexyStubs::$networkActive = true;
        \WpTexyStubs::$siteIds = [1, 2];
        \WpTexyStubs::$options['wp_texy_settings'] = ['post_types' => ['post']];

        $this->runUninstall();

        self::assertSame([1, 2], \WpTexyStubs::$switchedSites);
        self::assertArrayNotHasKey('wp_texy_settings', \WpTexyStubs::$options);
    }
}
