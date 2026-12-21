<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;

/**
 * Uložená politika u příspěvku.
 *
 * Ukládá se celý snapshot, ne jen jméno profilu. Změna definice politiky
 * v kódu tak nikdy nezmění vykreslení staršího obsahu — ten se řídí tím,
 * co platilo při uložení. Případná migrace je vědomé rozhodnutí, ne tichý
 * důsledek upgradu.
 */
final class PolicyStore
{
    public const META = '_wp_texy_policy';

    /**
     * Otisk obsahu (post_content + post_excerpt), ke kterému snapshot patří.
     *
     * Rozlišuje uložení, které obsah skutečně změnilo, od pouhého
     * přebudování cache nebo úpravy metadat: jen změna obsahu smí
     * snapshot přepočítat podle ukládajícího, jinak se užší snapshot
     * zachovává a nikdy se sám nerozšíří.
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
            return null;
        }

        try {
            return Policy::fromArray($decoded);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function store(int $postId, Policy $policy): void
    {
        if ($postId <= 0) {
            return;
        }

        $json = wp_json_encode(
            $policy->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if (is_string($json)) {
            update_post_meta($postId, self::META, wp_slash($json));
        }
    }

    /**
     * Otisk obsahu uložený se snapshotem, nebo null u starších příspěvků.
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
     * Otisk zdroje, ke kterému se snapshot váže.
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
