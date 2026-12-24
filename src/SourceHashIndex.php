<?php

declare(strict_types=1);

namespace WpTexy;

defined('ABSPATH') || exit;

/**
 * Hashes of the stored source of every flagged Texy post.
 *
 * The foreign the_content guard (a Texy post's source passed through the
 * filter without setup_postdata()) must tell an exact stored source apart
 * from genuinely foreign content. Comparing the candidate against every
 * flagged post's post_content is a LONGTEXT comparison without an index,
 * repeated for every the_content call carrying markup on non-Texy pages.
 * Instead the SHA-256 of each flagged source (and of its trimmed form,
 * which callers also pass) is kept in one option as a post ID => hashes
 * map, and the guard only hashes the candidate.
 *
 * The option is not autoloaded: it grows with the number of Texy posts
 * (about 130 bytes per post serialized) and most requests never need it.
 * WordPress caches it in the object cache after the first read of a
 * request, so the guard costs at most one indexed options lookup.
 *
 * The map is maintained on save_post (content change, flagging and
 * unflagging all pass through it) and on deleted_post. When the option is
 * missing — first run, deleted option, posts flagged before the index
 * existed — it is rebuilt from the database on first use. A post flagged
 * programmatically without a subsequent save joins the index on its next
 * save or on a rebuild; until then the guard does not recognize its
 * source, the same blind spot the exact-match lookup always had for
 * content changed outside WordPress.
 */
final class SourceHashIndex
{
    public const OPTION = 'wp_texy_source_hashes';

    /**
     * Is $content exactly (or after trimming) the stored source of some
     * flagged Texy post?
     */
    public function contains(string $content): bool
    {
        $hashes = self::hashesFor($content);

        foreach ($this->map() as $postHashes) {
            foreach ($hashes as $hash) {
                if (in_array($hash, $postHashes, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Brings the index in line with the post's current flag and content.
     * Called on every save_post, so it also covers unflagging.
     */
    public function sync(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }

        $post = get_post($postId);

        if (!$post instanceof \WP_Post || !PostMeta::isTexy($postId)) {
            $this->forget($postId);
            return;
        }

        $map = $this->map();
        $hashes = self::hashesFor($post->post_content);

        if (($map[$postId] ?? null) === $hashes) {
            return;
        }

        $map[$postId] = $hashes;
        $this->store($map);
    }

    public function forget(int $postId): void
    {
        $map = $this->map();

        if (!isset($map[$postId])) {
            return;
        }

        unset($map[$postId]);
        $this->store($map);
    }

    /**
     * @return array<int, list<string>>
     */
    private function map(): array
    {
        // Read fresh every time: WordPress caches the option, and a stale
        // in-request copy would miss saves made earlier in the request.
        $stored = get_option(self::OPTION, null);

        if (!is_array($stored)) {
            return $this->rebuild();
        }

        $map = [];

        foreach ($stored as $postId => $hashes) {
            if (!is_int($postId) || $postId <= 0 || !is_array($hashes)) {
                continue;
            }

            $valid = array_values(array_filter(
                $hashes,
                static fn (mixed $hash): bool => is_string($hash)
                    && preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1,
            ));

            if ($valid !== []) {
                $map[$postId] = $valid;
            }
        }

        return $map;
    }

    /**
     * Rebuilds the index from all flagged posts and stores it. Without a
     * database handle nothing is stored, so a later request retries
     * instead of pinning an empty index.
     *
     * @return array<int, list<string>>
     */
    private function rebuild(): array
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (!$wpdb instanceof \wpdb) {
            return [];
        }

        $sql = $wpdb->prepare(
            "SELECT p.ID, p.post_content FROM {$wpdb->posts} p"
            . " INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID"
            . ' AND m.meta_key = %s AND m.meta_value = %s',
            PostMeta::FLAG,
            '1',
        );
        $rows = $wpdb->get_results($sql);
        $map = [];

        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_object($row) && isset($row->ID, $row->post_content)
                    && is_numeric($row->ID) && is_string($row->post_content)
                ) {
                    $map[(int) $row->ID] = self::hashesFor($row->post_content);
                }
            }
        }

        $this->store($map);

        return $map;
    }

    /**
     * @param array<int, list<string>> $map
     */
    private function store(array $map): void
    {
        update_option(self::OPTION, $map, false);
    }

    /**
     * Hash of the source and, when it differs, of its trimmed form —
     * callers pass both shapes.
     *
     * @return list<string>
     */
    private static function hashesFor(string $content): array
    {
        $hashes = [hash('sha256', $content)];
        $trimmed = trim($content);

        if ($trimmed !== $content) {
            $hashes[] = hash('sha256', $trimmed);
        }

        return $hashes;
    }
}
