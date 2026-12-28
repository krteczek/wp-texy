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
     * Fingerprint of the Texy source and post_excerpt that the snapshot
     * belongs to. The source comes from FilteredSourceStore::sourceForPost()
     * (post_content_filtered, or post_content for a legacy post), never
     * from the fallback HTML in post_content.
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
     * Source-and-excerpt fingerprint stored with the snapshot, or null
     * for older posts.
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
     * Fingerprint of the Texy source and excerpt the snapshot is bound
     * to. Despite the parameter name, $content is the source returned by
     * FilteredSourceStore::sourceForPost(), not fallback HTML.
     */
    public static function contentHash(string $content, string $excerpt): string
    {
        // Hash each part separately: joining with a separator is ambiguous
        // when the content itself contains the separator, so a shifted
        // content/excerpt boundary could keep the same fingerprint.
        return hash('sha256', hash('sha256', $content) . hash('sha256', $excerpt));
    }

    /**
     * Does a stored fingerprint belong to this content? The pre-ambiguity
     * format (separator-joined) is accepted as a match so an upgrade does
     * not look like a content change and needlessly narrow snapshots on
     * the next save; the caller then stores the new format.
     */
    public static function contentHashMatches(string $stored, string $content, string $excerpt): bool
    {
        return hash_equals($stored, self::contentHash($content, $excerpt))
            || hash_equals($stored, hash('sha256', $content . "\0" . $excerpt));
    }

    public static function delete(int $postId): void
    {
        if ($postId > 0) {
            delete_post_meta($postId, self::META);
            delete_post_meta($postId, self::HASH_META);
        }
    }
}
