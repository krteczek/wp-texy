<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

if (!defined('WP_UNINSTALL_PLUGIN')) {
    define('WP_UNINSTALL_PLUGIN', 'wp-texy/texy.php');
}

/**
 * Uninstall: maže jen odvozená data, příznak a snapshot zůstávají;
 * na multisite projde všechny weby (plugin už je při odinstalaci
 * deaktivovaný, network aktivaci tedy nejde ověřit).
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
    public function uninstallKeepsFlagAndSnapshot(): void
    {
        \WpTexyStubs::$options['wp_texy_settings'] = ['post_types' => ['post']];
        \WpTexyStubs::$options['wp_texy_source_hashes'] = [10 => [str_repeat('a', 64)]];

        $this->runUninstall();

        self::assertArrayNotHasKey('wp_texy_settings', \WpTexyStubs::$options);
        self::assertArrayNotHasKey('wp_texy_source_hashes', \WpTexyStubs::$options);
        self::assertContains('_wp_texy_html', \WpTexyStubs::$deletedMetaKeys);
        // Příznak a snapshot jsou jediný záznam, které příspěvky nesou
        // zdroj obcházející KSES; smazat je by znemožnilo poznat je.
        self::assertNotContains('_wp_texy', \WpTexyStubs::$deletedMetaKeys);
        self::assertNotContains('_wp_texy_policy', \WpTexyStubs::$deletedMetaKeys);
        self::assertNotContains('_wp_texy_policy_hash', \WpTexyStubs::$deletedMetaKeys);
    }

    #[Test]
    public function multisiteUninstallCleansAllSites(): void
    {
        \WpTexyStubs::$isMultisite = true;
        \WpTexyStubs::$networkActive = false;
        \WpTexyStubs::$siteIds = [1, 2];
        \WpTexyStubs::$options['wp_texy_settings'] = ['post_types' => ['post']];

        $this->runUninstall();

        self::assertSame([1, 2], \WpTexyStubs::$switchedSites);
        self::assertArrayNotHasKey('wp_texy_settings', \WpTexyStubs::$options);
    }
}
