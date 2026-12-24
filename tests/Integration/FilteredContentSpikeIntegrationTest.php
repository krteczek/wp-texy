<?php

declare(strict_types=1);

namespace WpTexy\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;

/**
 * Spike post_content_filtered: zdroj v post_content_filtered, bezpečné
 * HTML v post_content. Ověřuje tři rizika přechodu: KSES na filtered
 * poli, revize vč. obnovení a slashování.
 */
final class FilteredContentSpikeIntegrationTest extends TestCase
{
    /** @var list<int> */
    private array $postIds = [];

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        if (!defined('WP_TEXY_INTEGRATION_AVAILABLE') || WP_TEXY_INTEGRATION_AVAILABLE !== true) {
            self::markTestSkipped('Activate WP Texy! in the WP_LOAD_PATH installation to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->postIds as $postId) {
            wp_delete_post($postId, true);
        }
        $this->postIds = [];

        if ($this->userIds !== []) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            foreach ($this->userIds as $userId) {
                wp_delete_user($userId);
            }
            $this->userIds = [];
        }
    }

    private function author(): int
    {
        $suffix = strtolower(wp_generate_password(12, false, false));
        $userId = wp_insert_user([
            'user_login' => 'wp_texy_spike_' . $suffix,
            'user_pass' => wp_generate_password(32),
            'user_email' => 'wp_texy_spike_' . $suffix . '@example.com',
            'role' => 'author',
        ]);
        self::assertNotInstanceOf(\WP_Error::class, $userId);
        $this->userIds[] = (int) $userId;

        return (int) $userId;
    }

    private function saveAsTexy(int $authorId, \WP_Post $post, string $source): \WP_Post
    {
        $oldUser = get_current_user_id();
        $oldPost = $_POST;
        wp_set_current_user($authorId);
        kses_init();
        $_POST = [
            '_wp_texy' => '1',
            'post_ID' => (string) $post->ID,
            'wp_texy_nonce' => wp_create_nonce('wp_texy_save_' . $post->ID),
        ];
        Plugin::instance()->maybeDisableKses();

        try {
            $result = wp_update_post([
                'ID' => $post->ID,
                'post_content' => wp_slash($source),
            ], true);
            self::assertNotInstanceOf(\WP_Error::class, $result);
        } finally {
            $_POST = $oldPost;
            wp_set_current_user($oldUser);
            remove_filter('wp_insert_post_data', [Plugin::instance(), 'filterInsertPostData'], 10);
            kses_init();
        }

        $updated = get_post($post->ID);
        self::assertInstanceOf(\WP_Post::class, $updated);

        return $updated;
    }

    private function createFlagged(int $authorId): \WP_Post
    {
        $postId = wp_insert_post([
            'post_title' => 'Spike',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => $authorId,
        ], true);
        self::assertNotInstanceOf(\WP_Error::class, $postId);
        update_post_meta((int) $postId, '_wp_texy', 1);
        $this->postIds[] = (int) $postId;
        $post = get_post((int) $postId);
        self::assertInstanceOf(\WP_Post::class, $post);

        return $post;
    }

    #[Test]
    public function sourceLivesInFilteredAndContentIsSafeHtml(): void
    {
        $authorId = $this->author();
        self::assertFalse(user_can($authorId, 'unfiltered_html'));
        $post = $this->createFlagged($authorId);
        $source = "/--code html\n<script>alert(1)</script>\n\\--";

        $updated = $this->saveAsTexy($authorId, $post, $source);

        // Riziko 1+3: KSES zdroj v filtered neořízl, backslash přežil.
        self::assertSame($source, $updated->post_content_filtered);
        // post_content je bezpečné HTML, deaktivace nic neotevře.
        self::assertStringNotContainsString('<script>', $updated->post_content);
        self::assertStringContainsString('&lt;script&gt;', $updated->post_content);
    }

    #[Test]
    public function revisionCarriesSourceAndRestoreMovesBoth(): void
    {
        $authorId = $this->author();
        $post = $this->createFlagged($authorId);
        $sourceV1 = "/--code html\n<script>alert(1)</script>\n\\--";
        $this->saveAsTexy($authorId, $post, $sourceV1);
        $sourceV2 = 'Druhá verze **tučně**';
        $this->saveAsTexy($authorId, $post, $sourceV2);

        $revisions = wp_get_post_revisions($post->ID);
        self::assertNotEmpty($revisions);
        $withV1 = null;
        foreach ($revisions as $revision) {
            if ($revision->post_content_filtered === $sourceV1) {
                $withV1 = $revision;
                break;
            }
        }
        self::assertNotNull($withV1, 'Revize musí nést zdroj v post_content_filtered.');

        $restoredId = wp_restore_post_revision($withV1->ID);
        self::assertNotFalse($restoredId);
        $restored = get_post($post->ID);
        self::assertInstanceOf(\WP_Post::class, $restored);
        self::assertSame($sourceV1, $restored->post_content_filtered);
        self::assertStringNotContainsString('<script>', $restored->post_content);
    }

    #[Test]
    public function autosaveKeepsSource(): void
    {
        $authorId = $this->author();
        $post = $this->createFlagged($authorId);
        $source = "/--code html\n<script>alert(1)</script>\n\\--";
        $this->saveAsTexy($authorId, $post, 'původní');

        $oldUser = get_current_user_id();
        $oldPost = $_POST;
        wp_set_current_user($authorId);
        kses_init();
        $_POST = [
            '_wp_texy' => '1',
            'post_ID' => (string) $post->ID,
            'wp_texy_nonce' => wp_create_nonce('wp_texy_save_' . $post->ID),
        ];
        Plugin::instance()->maybeDisableKses();

        try {
            $autosave = wp_create_post_autosave([
                'post_ID' => $post->ID,
                'post_content' => wp_slash($source),
                'post_title' => 'Spike',
            ]);
        } finally {
            $_POST = $oldPost;
            wp_set_current_user($oldUser);
            remove_filter('wp_insert_post_data', [Plugin::instance(), 'filterInsertPostData'], 10);
            kses_init();
        }

        self::assertNotInstanceOf(\WP_Error::class, $autosave);
        $autosavePost = get_post((int) $autosave);
        self::assertInstanceOf(\WP_Post::class, $autosavePost);
        self::assertSame($source, $autosavePost->post_content_filtered);
        self::assertStringNotContainsString('<script>', $autosavePost->post_content);
    }
}
