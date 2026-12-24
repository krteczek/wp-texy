<?php

declare(strict_types=1);

namespace WpTexy;

use Closure;

defined('ABSPATH') || exit;

/**
 * Stores the Texy source in `post_content_filtered`; `post_content`
 * holds safe fallback HTML.
 *
 * Core never prints `post_content_filtered`. The source is only rendered
 * by Texy under the author's policy, which is the security boundary.
 * What WordPress prints without the plugin (`post_content`) is HTML
 * passed through `wp_kses_post()`, so deactivation does not expose the
 * raw source. Legacy posts (flagged, empty filtered field, source still
 * in `post_content`) keep rendering and are converted on their next
 * save or by `wp texy migrate-filtered`.
 *
 * Save rules in wp_insert_post_data (data is slashed there, core
 * unslashes after):
 * - Verified form save of the post or its autosave: the form sends the
 *   source in `post_content`; it moves to `post_content_filtered` and
 *   `post_content` becomes the rendered, KSES-filtered fallback HTML.
 * - Any other save of a Texy post or its revision (Quick Edit, cron,
 *   REST content edit, revision copy/restore): the stored source wins
 *   and the fallback HTML is regenerated from it. An unverified edit of
 *   `post_content` is therefore overwritten, never silently adopted as
 *   the source; editors must use the form or the `texy_source` REST
 *   field. For a legacy post the incoming `post_content` still is the
 *   source, so it is moved instead.
 * - A verified save that unchecks Texy clears the filtered field and
 *   leaves the form content under core KSES, converting the post back
 *   to a plain WordPress post.
 */
final class FilteredSourceStore
{
    public const FIELD = 'post_content_filtered';

    /**
     * @param Closure(): int $verifiedPostId Post whose save request verified the Texy nonce, 0 if none.
     * @param Closure(): bool $verifiedMarksTexy Whether that request marks the post as Texy.
     * @param Closure(string, int, int): string $fallbackHtml Safe HTML for a source (post ID, author ID).
     */
    public function __construct(
        private readonly Closure $verifiedPostId,
        private readonly Closure $verifiedMarksTexy,
        private readonly Closure $fallbackHtml,
    ) {
    }

    public function register(): void
    {
        add_filter('wp_insert_post_data', [$this, 'filterInsertPostData'], 10, 4);
        add_filter('_wp_post_revision_fields', [$this, 'revisionFields'], 10, 2);
        add_filter('content_edit_pre', [$this, 'editorContent'], 10, 2);
    }

    /**
     * The Texy source of a post: the filtered field, or for a legacy
     * unmigrated post the old source still sitting in post_content.
     */
    public static function sourceForPost(\WP_Post $post): string
    {
        return $post->post_content_filtered !== ''
            ? $post->post_content_filtered
            : $post->post_content;
    }

    public static function isLegacy(\WP_Post $post): bool
    {
        return $post->post_content_filtered === '' && $post->post_content !== '';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $postarr
     * @param array<string, mixed> $unsanitizedPostarr
     * @return array<string, mixed>
     */
    public function filterInsertPostData(
        array $data,
        array $postarr,
        array $unsanitizedPostarr = [],
        bool $update = false,
    ): array {
        $isRevision = ($data['post_type'] ?? null) === 'revision';
        $targetId = $isRevision
            ? self::intValue($data['post_parent'] ?? null)
            : self::intValue($postarr['ID'] ?? null);
        $verifiedId = ($this->verifiedPostId)();
        $verified = $targetId > 0 && $targetId === $verifiedId;
        $marksTexy = $verified && ($this->verifiedMarksTexy)();

        if ($verified && !($this->verifiedMarksTexy)() && !$isRevision) {
            $data[self::FIELD] = '';

            return $data;
        }

        $flagged = $targetId > 0 && PostMeta::isTexy($targetId);
        $metaFlag = self::metaInputFlagsTexy($postarr) || self::metaInputFlagsTexy($unsanitizedPostarr);

        if (!$flagged && !$marksTexy && !$metaFlag) {
            return $data;
        }

        $isAutosave = $isRevision
            && is_string($data['post_name'] ?? null)
            && str_ends_with($data['post_name'], '-autosave-v1');
        $authorId = self::intValue($data['post_author'] ?? $postarr['post_author'] ?? null);

        if ($marksTexy && (!$isRevision || $isAutosave)) {
            $source = $this->formSource($unsanitizedPostarr);

            return $this->withSource($data, $source, $targetId, $authorId, regenerateHtml: true);
        }

        if ($isRevision && !$isAutosave) {
            $source = self::unslashedString($unsanitizedPostarr[self::FIELD] ?? null);

            if ($source === '') {
                $source = self::unslashedString($unsanitizedPostarr['post_content'] ?? null);

                if ($source === '') {
                    return $data;
                }
            }

            return $this->withSource($data, $source, $targetId, $authorId, regenerateHtml: false);
        }

        $stored = self::unslashedString($unsanitizedPostarr[self::FIELD] ?? null);

        if ($stored !== '') {
            return $this->withSource($data, $stored, $targetId, $authorId, regenerateHtml: true);
        }

        $incoming = self::unslashedString($unsanitizedPostarr['post_content'] ?? null);

        if ($incoming === '' && $targetId > 0 && $flagged) {
            return $data;
        }

        return $this->withSource($data, $incoming, $targetId, $authorId, regenerateHtml: true);
    }

    /**
     * Revisions carry the source too, but only for Texy posts.
     *
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    public function revisionFields(array $fields, mixed $post = null): array
    {
        $postId = self::revisionTargetId($post);
        $label = __('Texy! source', 'wp-texy');

        if ($postId > 0 && PostMeta::isTexy($postId)) {
            $fields[self::FIELD] = $label;
        } elseif (($fields[self::FIELD] ?? null) === $label) {
            // Core keeps the filtered result in a static variable and
            // feeds it back next time, so our field would leak to every
            // later post of the request. Remove only what we added.
            unset($fields[self::FIELD]);
        }

        return $fields;
    }

    /**
     * The editor edits the source, never the fallback HTML.
     */
    public function editorContent(mixed $content, mixed $postId = 0): mixed
    {
        $id = self::intValue($postId);

        if ($id <= 0 || !PostMeta::isTexy($id)) {
            return $content;
        }

        $source = get_post_field(self::FIELD, $id, 'raw');

        return is_string($source) && $source !== '' ? $source : $content;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withSource(
        array $data,
        string $source,
        int $targetId,
        int $authorId,
        bool $regenerateHtml,
    ): array {
        // $data is slashed here; core unslashes it after the filter, so
        // the restored source must stay slashed or core's second unslash
        // would strip real backslashes (the \-- closing a code block).
        $data[self::FIELD] = wp_slash($source);

        if ($regenerateHtml) {
            $data['post_content'] = wp_slash(($this->fallbackHtml)($source, $targetId, $authorId));
        }

        return $data;
    }

    /**
     * Source from the verified form.
     *
     * Filter contract: `content_save_pre` filters apply to the source
     * exactly once, minus KSES (`wp_filter_post_kses` is removed for
     * the replay and restored after, also on a throwing filter), so a
     * plugin editing the source through `content_save_pre` is honoured
     * and HTML code samples survive. Core already ran the same filters
     * on the incoming `post_content`, but that result is discarded —
     * the replay starts from the unsanitized form value, so a filter
     * with side effects runs twice while its transformation lands
     * once. `content_filtered_save_pre` filters do not apply to the
     * source: core ran them on the incoming filtered field, which the
     * store overwrites. Other save paths (REST `texy_source`,
     * programmatic) apply neither hook to the source.
     *
     * @param array<string, mixed> $unsanitizedPostarr
     */
    private function formSource(array $unsanitizedPostarr): string
    {
        $content = self::unslashedString($unsanitizedPostarr['post_content'] ?? null);
        $ksesPriority = has_filter('content_save_pre', 'wp_filter_post_kses');

        if ($ksesPriority !== false) {
            remove_filter('content_save_pre', 'wp_filter_post_kses', $ksesPriority);
        }

        try {
            $filtered = apply_filters('content_save_pre', wp_slash($content));
        } finally {
            if ($ksesPriority !== false) {
                add_filter('content_save_pre', 'wp_filter_post_kses', $ksesPriority);
            }
        }

        return is_string($filtered) ? self::unslashedString($filtered) : $content;
    }

    /**
     * @param array<string, mixed> $postarr
     */
    private static function metaInputFlagsTexy(array $postarr): bool
    {
        $meta = $postarr['meta_input'] ?? null;

        return is_array($meta)
            && isset($meta[PostMeta::FLAG])
            && (int) $meta[PostMeta::FLAG] === 1;
    }

    private static function revisionTargetId(mixed $post): int
    {
        if ($post instanceof \WP_Post) {
            return $post->post_type === 'revision' ? $post->post_parent : $post->ID;
        }

        if (is_array($post)) {
            if (($post['post_type'] ?? null) === 'revision') {
                return self::intValue($post['post_parent'] ?? null);
            }

            return self::intValue($post['ID'] ?? null);
        }

        return 0;
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function unslashedString(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $unslashed = wp_unslash($value);

        return is_string($unslashed) ? $unslashed : '';
    }
}
