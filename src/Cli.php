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

        // Spike skeleton: migrate flagged posts to post_content_filtered.
        // Dry-run by default; --apply performs the move. Source is the
        // current post_content, safe HTML is rendered by the save path.
        \WP_CLI::add_command('texy migrate-filtered', static function (array $args, array $assoc): void {
            $apply = isset($assoc['apply']);
            $ids = get_posts([
                'post_type' => 'any',
                'post_status' => 'any',
                'posts_per_page' => -1,
                'fields' => 'ids',
                'meta_key' => '_wp_texy',
                'meta_value' => '1',
            ]);
            $moved = 0;

            foreach ($ids as $id) {
                $post = get_post((int) $id);

                if (!$post instanceof \WP_Post || $post->post_content_filtered !== '') {
                    continue;
                }

                if ($apply) {
                    // TODO spike: route through the verified save path so
                    // policy snapshot and safe HTML are recomputed.
                    $result = wp_update_post([
                        'ID' => $post->ID,
                        'post_content_filtered' => wp_slash($post->post_content),
                    ]);

                    if ($result === 0) {
                        continue;
                    }
                }
                $moved++;
            }

            \WP_CLI::success(sprintf(
                '%s %d posts.',
                $apply ? 'Migrated' : 'Would migrate',
                $moved,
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
