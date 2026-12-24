<?php

declare(strict_types=1);

namespace WpTexy;

defined('ABSPATH') || exit;

/**
 * WP-CLI commands.
 *
 * `wp texy cache flush`       — deletes the rendered HTML
 * `wp texy cache rebuild`     — deletes and re-renders all Texy posts,
 *                               refreshing the fallback HTML in post_content
 * `wp texy migrate-filtered`  — lists legacy posts whose Texy source still
 *                               sits in post_content (dry-run);
 *                               `--apply` converts them to the
 *                               post_content_filtered format. Idempotent.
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

        \WP_CLI::add_command(
            'texy migrate-filtered',
            static function (array $args, array $assocArgs) use ($plugin): void {
                $apply = isset($assocArgs['apply']);
                $result = $plugin->migrateFilteredSource($apply);

                foreach ($result['ids'] as $postId) {
                    \WP_CLI::log(sprintf(
                        /* translators: %d: post ID */
                        __('Legacy Texy post: %d', 'wp-texy'),
                        $postId,
                    ));
                }

                foreach ($result['failed'] as $postId) {
                    \WP_CLI::warning(sprintf(
                        /* translators: %d: post ID */
                        __('Failed to convert legacy Texy post: %d', 'wp-texy'),
                        $postId,
                    ));
                }

                if ($apply) {
                    \WP_CLI::success(sprintf(
                        /* translators: %d: number of converted posts */
                        _n('Converted %d post.', 'Converted %d posts.', $result['converted'], 'wp-texy'),
                        $result['converted'],
                    ));
                } else {
                    \WP_CLI::success(sprintf(
                        /* translators: %d: number of legacy posts */
                        _n(
                            '%d legacy post would be converted. Re-run with --apply to convert.',
                            '%d legacy posts would be converted. Re-run with --apply to convert.',
                            count($result['ids']),
                            'wp-texy',
                        ),
                        count($result['ids']),
                    ));
                }
            },
        );
    }
}
