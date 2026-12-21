<?php

declare(strict_types=1);

namespace WpTexy;

/**
 * Texy flag on a post.
 *
 * The flag is the single source of truth for rendering and for disabling
 * the editors. It is stored on every save (even as 0), so "missing"
 * means older content with no decision, not "not Texy" of unclear origin.
 */
final class PostMeta
{
    public const FLAG = '_wp_texy';

    public static function isTexy(int $postId): bool
    {
        return $postId > 0 && (int) get_post_meta($postId, self::FLAG, true) === 1;
    }

    public static function set(int $postId, bool $isTexy): void
    {
        if ($postId <= 0) {
            return;
        }

        update_post_meta($postId, self::FLAG, $isTexy ? 1 : 0);
    }
}
