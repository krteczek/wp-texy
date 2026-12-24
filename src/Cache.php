<?php

declare(strict_types=1);

namespace WpTexy;

use Texy\Texy;

/**
 * Cache of rendered HTML.
 *
 * The cache is only an optimization: the key includes the source, policy,
 * locale, configuration, engine version and the "epoch" (bumped by a
 * settings change or an upgrade). Without a fingerprint match the HTML
 * is never used.
 *
 * The record (a single meta) holds several fingerprint => HTML slots:
 * the full content, a page after <!--nextpage-->, the detail view with
 * the <!--more--> anchor and the excerpt each have their own fingerprint
 * and must not overwrite each other (thrash). With concurrent writes the
 * whole record stays from a single generation; at worst a slot is lost,
 * HTML belonging to another fingerprint is never used.
 */
final class Cache
{
    public const HTML_META = '_wp_texy_html';

    /** Separate fingerprint from older versions; kept only for cleanup. */
    public const LEGACY_FINGERPRINT_META = '_wp_texy_html_fingerprint';

    public const EPOCH_OPTION = 'wp_texy_cache_epoch';

    /**
     * Cache format version. Changing it also invalidates fingerprints
     * created by an older plugin version (4: multiple fingerprint => HTML
     * slots in a single record; 5: HtmlAttributePolicyPass enforces the
     * attribute and URL policy on raw HTML for every profile; 6: the pass
     * also removes `ping` for everyone and `on*`/`srcdoc` for non-trusted
     * policies; 7: every `srcset` candidate is checked against the image
     * URL policy, so cached HTML from format 6 may still contain a
     * forbidden candidate).
     */
    private const FORMAT = 7;

    /** How many segments of one post are kept (full content, pages, detail, excerpt). */
    private const MAX_ENTRIES = 6;

    /** Record size cap; larger HTML is simply not cached. */
    private const MAX_RECORD_BYTES = 1048576;

    /** @var array<int, array<string, string>> Decoded records, per request. */
    private array $decoded = [];

    public function fingerprint(
        string $source,
        Policy $policy,
        string $locale,
        RenderConfig $config,
        string $syntaxFingerprint = '',
        string $variant = '',
    ): string {
        $parts = [
            'wp-texy:' . $this->pluginVersion(),
            'texy:' . Texy::Version,
            'format:' . self::FORMAT,
            'epoch:' . $this->epoch(),
            'source:' . hash('sha256', $source),
            'policy:' . $policy->fingerprint(),
            'locale:' . $locale,
            'config:' . $config->fingerprint(),
            'syntax:' . $syntaxFingerprint,
        ];

        // The variant distinguishes the excerpt from the full HTML of the
        // same source; an empty variant keeps full-content fingerprints
        // unchanged.
        if ($variant !== '') {
            $parts[] = 'variant:' . $variant;
        }

        return hash('sha256', implode('|', $parts));
    }

    public function get(int $postId, string $fingerprint): ?string
    {
        $entries = $this->entries($postId);

        foreach ($entries as $storedFingerprint => $html) {
            if (hash_equals($storedFingerprint, $fingerprint)) {
                return $html;
            }
        }

        return null;
    }

    /**
     * Fingerprint of the most recently stored slot (for diagnostics and tests).
     */
    public function storedFingerprint(int $postId): ?string
    {
        $entries = $this->entries($postId);

        return $entries === [] ? null : array_key_last($entries);
    }

    /**
     * Fingerprints of all stored slots (for diagnostics and tests).
     *
     * @return list<string>
     */
    public function storedFingerprints(int $postId): array
    {
        return array_keys($this->entries($postId));
    }

    public function put(int $postId, string $fingerprint, string $html): void
    {
        if ($postId <= 0 || strlen($html) > self::MAX_RECORD_BYTES) {
            return;
        }

        $entries = $this->entries($postId);
        unset($entries[$fingerprint]);
        $entries[$fingerprint] = $html;

        // The oldest slots drop out first; the record must not bloat post meta.
        while (count($entries) > self::MAX_ENTRIES || $this->entriesBytes($entries) > self::MAX_RECORD_BYTES) {
            unset($entries[array_key_first($entries)]);
        }

        // The cap is on the stored record, not on the raw HTML: check the
        // serialized size too and drop the oldest slots until it fits.
        // Unescaped unicode keeps non-ASCII HTML from inflating several-fold.
        do {
            $record = json_encode(['e' => $entries], JSON_UNESCAPED_UNICODE);

            // json_encode rejects invalid UTF-8; such HTML is not cached.
            if ($record === false) {
                return;
            }

            if (strlen($record) <= self::MAX_RECORD_BYTES) {
                break;
            }

            unset($entries[array_key_first($entries)]);
        } while ($entries !== []);

        if ($entries === []) {
            return;
        }

        // One meta = one write: slots cannot belong to different generations.
        // update_post_meta() unslashes the value (update_metadata() calls
        // wp_unslash()), so without wp_slash() the record would lose backslashes.
        update_post_meta($postId, self::HTML_META, wp_slash($record));
        $this->decoded[$postId] = $entries;
    }

    /**
     * @param array<string, string> $entries
     */
    private function entriesBytes(array $entries): int
    {
        $bytes = 0;

        foreach ($entries as $fingerprint => $html) {
            $bytes += strlen($fingerprint) + strlen($html);
        }

        return $bytes;
    }

    public function forget(int $postId): void
    {
        if ($postId <= 0) {
            return;
        }

        unset($this->decoded[$postId]);
        delete_post_meta($postId, self::HTML_META);
        delete_post_meta($postId, self::LEGACY_FINGERPRINT_META);
    }

    public function epoch(): string
    {
        $epoch = get_option(self::EPOCH_OPTION, '0');

        return is_scalar($epoch) ? (string) $epoch : '0';
    }

    private function pluginVersion(): string
    {
        $version = defined('WP_TEXY_VERSION') ? constant('WP_TEXY_VERSION') : 'dev';

        return is_string($version) ? $version : 'dev';
    }

    public function bumpEpoch(): void
    {
        // Monotonic even with two changes in the same second or after the clock moves back.
        $next = max(time(), (int) $this->epoch() + 1);

        update_option(self::EPOCH_OPTION, (string) $next, false);
    }

    /**
     * @return list<int>
     */
    public function texyPostIds(): array
    {
        $ids = get_posts([
            'post_type' => 'any',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_key' => PostMeta::FLAG,
            'meta_value' => '1',
        ]);

        return array_values(array_filter($ids, 'is_int'));
    }

    /**
     * Deletes the rendered HTML of all Texy posts.
     */
    public function flushAll(): int
    {
        $ids = $this->texyPostIds();

        foreach ($ids as $postId) {
            $this->forget($postId);
        }

        return count($ids);
    }

    /**
     * Slots of the stored record; a corrupted or older format = empty cache.
     *
     * @return array<string, string>
     */
    private function entries(int $postId): array
    {
        if ($postId <= 0) {
            return [];
        }

        // The record can approach 1 MiB; decoding it on every get()/put()
        // of the same request (archive loops, cachePut verification) is
        // wasted work. put()/forget() keep the memo in sync.
        if (isset($this->decoded[$postId])) {
            return $this->decoded[$postId];
        }

        $stored = get_post_meta($postId, self::HTML_META, true);

        if (!is_string($stored) || $stored === '') {
            return $this->decoded[$postId] = [];
        }

        $decoded = json_decode($stored, true);

        if (!is_array($decoded) || !is_array($decoded['e'] ?? null)) {
            return $this->decoded[$postId] = [];
        }

        $entries = [];

        foreach ($decoded['e'] as $fingerprint => $html) {
            if (is_string($fingerprint) && is_string($html)) {
                $entries[$fingerprint] = $html;
            }
        }

        return $this->decoded[$postId] = $entries;
    }
}
