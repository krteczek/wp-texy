<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;

/**
 * Policy stored with a post.
 *
 * The whole snapshot is stored, not just the profile name. A change to the
 * policy definition in code therefore never changes how older content is
 * rendered — it follows what applied when it was saved. Any migration is a
 * deliberate decision, not a silent consequence of an upgrade.
 */
final class PolicyStore
{
    public const META = '_wp_texy_policy';

    /**
     * Fingerprint of the content (post_content + post_excerpt) that the
     * snapshot belongs to.
     *
     * It distinguishes a save that actually changed the content from a mere
     * cache rebuild or metadata edit: only a content change may recompute
     * the snapshot based on who is saving; otherwise the narrower snapshot
     * is kept and never widens on its own.
     */
    public const HASH_META = '_wp_texy_policy_hash';

    public static function forPost(int $postId): ?Policy
    {
        if ($postId <= 0) {
            return null;
        }

        $stored = get_post_meta($postId, self::META, true);

        if (!is_string($stored) || $stored === '') {
            return null;
        }

        $decoded = json_decode($stored, true);

        if (!is_array($decoded)) {
            // A corrupted snapshot (including invalid UTF-8) must not fall back
            // to the author's broader policy: the strictest policy applies.
            return self::corruptSnapshotPolicy();
        }

        try {
            return Policy::fromArray($decoded);
        } catch (InvalidArgumentException) {
            return self::corruptSnapshotPolicy();
        }
    }

    /**
     * Stores the snapshot. Returns false when the write failed — the caller
     * must not then assume the narrower snapshot is actually in the database.
     */
    public static function store(int $postId, Policy $policy): bool
    {
        if ($postId <= 0) {
            return false;
        }

        $json = wp_json_encode(
            $policy->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if (!is_string($json)) {
            return false;
        }

        return update_post_meta($postId, self::META, wp_slash($json)) !== false;
    }

    /**
     * Strictest policy for a corrupted snapshot: no syntax, no HTML.
     */
    private static function corruptSnapshotPolicy(): Policy
    {
        return new Policy(Profiles::GUEST, [], allowedTags: false, version: Profiles::VERSION);
    }

    /**
     * Content fingerprint stored with the snapshot, or null for older posts.
     */
    public static function hashForPost(int $postId): ?string
    {
        if ($postId <= 0) {
            return null;
        }

        $hash = get_post_meta($postId, self::HASH_META, true);

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    public static function storeHash(int $postId, string $hash): void
    {
        if ($postId > 0) {
            update_post_meta($postId, self::HASH_META, $hash);
        }
    }

    /**
     * Fingerprint of the source the snapshot is bound to.
     */
    public static function contentHash(string $content, string $excerpt): string
    {
        return hash('sha256', $content . "\0" . $excerpt);
    }

    public static function delete(int $postId): void
    {
        if ($postId > 0) {
            delete_post_meta($postId, self::META);
            delete_post_meta($postId, self::HASH_META);
        }
    }
}
