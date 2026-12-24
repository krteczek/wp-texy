<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;

/**
 * Varování před deaktivací se ukazuje na obrazovce Pluginy, dokud plugin
 * běží; po deaktivaci už jeho kód notice nevykreslí.
 */
final class DeactivationNoticeTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [1 => ['activate_plugins']];
        \WpTexyStubs::$postIds = [10];
        $screen = new \stdClass();
        $screen->id = 'plugins';
        \WpTexyStubs::$screen = $screen;
    }

    protected function tearDown(): void
    {
        \WpTexyStubs::reset();
    }

    private function notice(): string
    {
        ob_start();
        Plugin::instance()->deactivationWarningNotice();

        return (string) ob_get_clean();
    }

    #[Test]
    public function warnsOnPluginsScreenWhenFlaggedPostsExist(): void
    {
        $html = $this->notice();

        self::assertStringContainsString('notice-warning', $html);
        self::assertStringContainsString('docs/deactivation-guard.md', $html);
        self::assertStringContainsString('Before deactivating WP Texy!', $html);
    }

    #[Test]
    public function silentWithoutFlaggedPostsCapabilityOrPluginsScreen(): void
    {
        \WpTexyStubs::$postIds = [];
        self::assertSame('', $this->notice());

        \WpTexyStubs::$postIds = [10];
        \WpTexyStubs::$caps = [1 => []];
        self::assertSame('', $this->notice());

        \WpTexyStubs::$caps = [1 => ['activate_plugins']];
        $screen = new \stdClass();
        $screen->id = 'dashboard';
        \WpTexyStubs::$screen = $screen;
        self::assertSame('', $this->notice());
    }
}
