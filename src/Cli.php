<?php

declare(strict_types=1);

namespace WpTexy;

defined('ABSPATH') || exit;

/**
 * WP-CLI příkazy pro správu cache.
 *
 * `wp texy cache flush`   — smaže vykreslené HTML
 * `wp texy cache rebuild` — smaže a znovu vyrenderuje všechny Texy příspěvky
 */
final class Cli
{
    public static function register(Plugin $plugin): void
    {
        \WP_CLI::add_command('texy cache flush', static function () use ($plugin): void {
            $count = $plugin->cache()->flushAll();

            \WP_CLI::success(sprintf('Smazáno %d položek cache.', $count));
        });

        \WP_CLI::add_command('texy cache rebuild', static function () use ($plugin): void {
            $plugin->cache()->flushAll();
            $count = $plugin->rebuildCache();

            \WP_CLI::success(sprintf('Přebudováno %d příspěvků.', $count));
        });
    }
}
