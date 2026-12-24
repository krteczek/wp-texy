<?php

declare(strict_types=1);

namespace WpTexy\Spike;

defined('ABSPATH') || exit;

/**
 * SPIKE (not booted by the plugin): the Texy source lives in
 * `post_content_filtered`, `post_content` holds safe HTML.
 *
 * Purpose: verify against real WordPress that
 * 1. KSES on `content_filtered_save_pre` can be bypassed for the source
 *    while every other field and post stays under core KSES,
 * 2. revisions, autosaves and revision restore carry the source whole,
 * 3. slashing survives every path (`\--` closing a code block).
 *
 * Why the source may skip KSES here at all: core never prints
 * `post_content_filtered`. The source is only ever rendered by Texy under
 * the author's policy, which is the real security boundary. What WordPress
 * prints without the plugin (`post_content`) is HTML passed through
 * `wp_kses_post()`, so deactivation no longer exposes raw source.
 *
 * Rules in wp_insert_post_data (data is slashed there, core unslashes after):
 * - Verified form save of the post or its autosave: the form sends the
 *   source in `post_content`; it moves to `post_content_filtered` and
 *   `post_content` becomes the rendered, KSES-filtered fallback HTML.
 * - Any other save of a Texy post or its revision (Quick Edit, cron,
 *   revision copy, revision restore): the source arrives as the DB copy
 *   in `post_content_filtered`; it is restored unfiltered. For the post
 *   itself the fallback HTML is regenerated from it.
 *
 * The spike uses its own flag so the regular plugin pipeline (which still
 * expects the source in post_content) ignores these posts.
 */
final class FilteredSourceStore
{
    public const FLAG = '_wp_texy_source_v2';

    public const REVISION_FIELD = 'post_content_filtered';

    /** Post whose save request verified the Texy nonce (set by the caller). */
    private int $verifiedPostId = 0;

    public function register(): void
    {
        add_filter('wp_insert_post_data', [$this, 'filterInsertPostData'], 10, 4);
        add_filter('_wp_post_revision_fields', [$this, 'revisionFields'], 10, 2);
        add_filter('content_edit_pre', [$this, 'editorContent'], 10, 2);
        add_filter('the_content', [$this, 'renderContent'], 5);
    }

    public function unregister(): void
    {
        remove_filter('wp_insert_post_data', [$this, 'filterInsertPostData'], 10);
        remove_filter('_wp_post_revision_fields', [$this, 'revisionFields'], 10);
        remove_filter('content_edit_pre', [$this, 'editorContent'], 10);
        remove_filter('the_content', [$this, 'renderContent'], 5);
        $this->verifiedPostId = 0;
    }

    /**
     * In the real implementation this comes from the metabox nonce check
     * (Plugin::requestMarksTexyPostId()).
     */
    public function verify(int $postId): void
    {
        $this->verifiedPostId = $postId;
    }

    public static function isTexy(int $postId): bool
    {
        return $postId > 0 && (int) get_post_meta($postId, self::FLAG, true) === 1;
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

        if ($targetId <= 0 || !self::isTexy($targetId)) {
            return $data;
        }

        $isAutosave = $isRevision
            && is_string($data['post_name'] ?? null)
            && str_ends_with($data['post_name'], '-autosave-v1');
        $verified = $targetId === $this->verifiedPostId;

        if ($verified && (!$isRevision || $isAutosave)) {
            // The edit form sends the source in post_content.
            $source = self::unslashedString($unsanitizedPostarr['post_content'] ?? null);

            return $this->withSource($data, $source, $targetId, regenerateHtml: true);
        }

        // DB copy: Quick Edit / cron merge the stored row, a revision copies
        // the parent's fields, a restore copies the revision's fields.
        $source = self::unslashedString($unsanitizedPostarr[self::REVISION_FIELD] ?? null);

        if ($source === '') {
            // Nothing to restore: whatever KSES produced stays (fail closed).
            return $data;
        }

        return $this->withSource($data, $source, $targetId, regenerateHtml: !$isRevision);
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

        // Spike: untranslated on purpose (keeps languages/ untouched).
        $label = 'Texy! source';

        if ($postId > 0 && self::isTexy($postId)) {
            $fields[self::REVISION_FIELD] = $label;
        } elseif (($fields[self::REVISION_FIELD] ?? null) === $label) {
            // Core keeps the filtered result in a static variable and feeds
            // it back next time, so our field would leak to every later
            // post of the request. Remove only what we added.
            unset($fields[self::REVISION_FIELD]);
        }

        return $fields;
    }

    /**
     * The editor edits the source, never the fallback HTML.
     */
    public function editorContent(mixed $content, mixed $postId = 0): mixed
    {
        $id = self::intValue($postId);

        if (!self::isTexy($id)) {
            return $content;
        }

        $source = get_post_field(self::REVISION_FIELD, $id, 'raw');

        return is_string($source) ? $source : $content;
    }

    /**
     * While the plugin runs, the output is rendered from the source under
     * the current policy, exactly as today; post_content is only the
     * fallback for when the plugin does not run.
     */
    public function renderContent(string $content): string
    {
        $post = get_post();

        if (!$post instanceof \WP_Post || !self::isTexy($post->ID) || post_password_required($post)) {
            return $content;
        }

        if ($content !== $post->post_content) {
            // Foreign string or a paginated segment of the fallback: not ours
            // to render. Pagination is an open question of the spike.
            return $content;
        }

        return wp_texy_render($post->post_content_filtered, [
            'post_id' => $post->ID,
            'author_id' => (int) $post->post_author,
        ]);
    }

    /**
     * Safe fallback HTML for post_content.
     */
    public static function fallbackHtml(string $source, int $postId): string
    {
        $authorId = self::intValue(get_post_field('post_author', $postId, 'raw'));

        return wp_kses_post(wp_texy_render($source, [
            'post_id' => $postId,
            'author_id' => $authorId,
        ]));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withSource(array $data, string $source, int $targetId, bool $regenerateHtml): array
    {
        // $data is slashed here; core unslashes it after the filter.
        $data[self::REVISION_FIELD] = wp_slash($source);

        if ($regenerateHtml) {
            $data['post_content'] = wp_slash(self::fallbackHtml($source, $targetId));
        }

        return $data;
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
