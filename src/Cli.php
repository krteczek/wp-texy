<?php

declare(strict_types=1);

namespace WpTexy;

defined('ABSPATH') || exit;

/**
 * WP-CLI commands for cache management.
 *
 * `wp texy cache flush`   — deletes the rendered HTML
 * `wp texy cache rebuild` — deletes and re-renders all Texy posts
 */
final class Cli
{
    public static function register(Plugin $plugin): void
    {
        \WP_CLI::add_command('texy cache flush', static function () use ($plugin): void {
            $count = $plugin->cache()->flushAll();

            \WP_CLI::success(sprintf(
                /* translators: %d: number of deleted cache entries */
                _n('Deleted %d cache entry.', 'Deleted %d cache entries.', $count, 'wp-texy'),
                $count,
            ));
        });

        \WP_CLI::add_command('texy cache rebuild', static function () use ($plugin): void {
            $count = $plugin->rebuildCache();

            // The count means posts with HTML actually stored in the cache;
            // failed renders are not counted.
            \WP_CLI::success(sprintf(
                /* translators: %d: number of posts with a rebuilt cache */
                _n('Cache rebuilt for %d post.', 'Cache rebuilt for %d posts.', $count, 'wp-texy'),
                $count,
            ));
        });
    }
}
