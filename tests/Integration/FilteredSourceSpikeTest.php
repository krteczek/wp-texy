<?php

declare(strict_types=1);

namespace WpTexy\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Spike\FilteredSourceStore;

/**
 * SPIKE: zdroj v post_content_filtered, bezpečné HTML v post_content.
 *
 * Ověřuje tři rizika na skutečném WordPressu jako autor bez unfiltered_html:
 * KSES na content_filtered_save_pre, revize (vč. obnovení a autosave)
 * a slashování. Plugin třídu nebootuje; test ji registruje sám.
 */
final class FilteredSourceSpikeTest extends TestCase
{
    /**
     * Zpětná lomítka: `\--` uzavírá blok kódu, `\\` a `C:\` musí přežít.
     */
    private const SOURCE = <<<'TEXY'
        Pokus se zdrojem
        ****************

        Cesta C:\Windows\temp a dvojité \\ lomítko, uvozovky "a" i 'b'.

        /--code php
        echo "a\nb";
        \--

        <script>alert(1)</script> <img src=x onerror=alert(2)>

        Za blokem kódu.
        TEXY;

    private FilteredSourceStore $store;

    /** @var list<int> */
    private array $postIds = [];

    /** @var list<int> */
    private array $userIds = [];

    private int $oldUser = 0;

    protected function setUp(): void
    {
        if (!defined('WP_TEXY_INTEGRATION_AVAILABLE') || WP_TEXY_INTEGRATION_AVAILABLE !== true) {
            self::markTestSkipped('Activate WP Texy! in the WP_LOAD_PATH installation to run integration tests.');
        }

        require_once ABSPATH . 'wp-admin/includes/post.php';

        $this->oldUser = get_current_user_id();
        $this->store = new FilteredSourceStore();
        $this->store->register();
    }

    protected function tearDown(): void
    {
        $this->store->unregister();
        wp_set_current_user($this->oldUser);
        kses_init();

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

    #[Test]
    public function coreKsesFiltersPostContentFilteredWithoutTheSpike(): void
    {
        $this->store->unregister();
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);

        $this->updateAsForm($post->ID, ['post_content_filtered' => self::SOURCE], verify: false);

        $stored = $this->raw($post->ID, 'post_content_filtered');
        self::assertStringNotContainsString('<script>', $stored, 'Bez výjimky KSES zdroj poškodí – riziko je reálné.');
        self::assertNotSame(self::SOURCE, $stored);
    }

    #[Test]
    public function verifiedSaveStoresSourceWholeAndSafeHtml(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);

        $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);

        self::assertSame(self::SOURCE, $this->raw($post->ID, 'post_content_filtered'));
        $this->assertSafeHtml($this->raw($post->ID, 'post_content'));
        self::assertStringContainsString('Za blokem kódu', $this->raw($post->ID, 'post_content'));
        self::assertStringContainsString('C:\Windows\temp', $this->raw($post->ID, 'post_content'));
    }

    #[Test]
    public function otherPostsInTheSameRequestStayUnderKses(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $texy = $this->createTexyPost($authorId);
        $otherTexy = $this->createTexyPost($authorId);
        $plain = $this->createPlainPost($authorId);

        $this->updateAsForm($texy->ID, ['post_content' => self::SOURCE]);

        // Běžný příspěvek v témže požadavku: KSES na obou polích.
        wp_update_post(wp_slash([
            'ID' => $plain->ID,
            'post_content' => '<script>alert(3)</script>ok',
            'post_content_filtered' => '<script>alert(4)</script>ok',
        ]));
        self::assertStringNotContainsString('<script>', $this->raw($plain->ID, 'post_content'));
        self::assertStringNotContainsString('<script>', $this->raw($plain->ID, 'post_content_filtered'));

        // Jiný Texy příspěvek bez ověření: post_content projde KSES a HTML
        // se přegeneruje z uloženého zdroje, ne z příchozího obsahu.
        wp_update_post(wp_slash([
            'ID' => $otherTexy->ID,
            'post_content' => '<script>alert(5)</script>',
        ]));
        $this->assertSafeHtml($this->raw($otherTexy->ID, 'post_content'));
        self::assertSame('Původní zdroj', $this->raw($otherTexy->ID, 'post_content_filtered'));
    }

    #[Test]
    public function quickEditWithoutNonceKeepsSource(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);

        // Quick Edit / cron: wp_update_post sloučí uložený řádek, bez nonce.
        wp_update_post(['ID' => $post->ID, 'post_title' => 'Rychlá úprava']);

        self::assertSame(self::SOURCE, $this->raw($post->ID, 'post_content_filtered'));
        $this->assertSafeHtml($this->raw($post->ID, 'post_content'));
    }

    #[Test]
    public function revisionsCarryTheSourceAndRestoreKeepsItWhole(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $sourceV2 = self::SOURCE . "\n\nDruhá verze \\-- s lomítkem.";

        $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);
        $revisionV1 = $this->latestRevision($post->ID);
        self::assertSame(self::SOURCE, $revisionV1->post_content_filtered, 'Revize musí nést zdroj.');
        $this->assertSafeHtml($revisionV1->post_content);

        $this->updateAsForm($post->ID, ['post_content' => $sourceV2]);
        self::assertSame($sourceV2, $this->latestRevision($post->ID)->post_content_filtered);

        // Obnovení: wp_update_post s ID rodiče, bez Texy nonce.
        $restored = wp_restore_post_revision($revisionV1->ID);
        self::assertSame($post->ID, $restored);

        self::assertSame(self::SOURCE, $this->raw($post->ID, 'post_content_filtered'));
        $html = $this->raw($post->ID, 'post_content');
        $this->assertSafeHtml($html);
        self::assertStringNotContainsString('Druhá verze', $html);
    }

    #[Test]
    public function revisionFieldOnlyForTexyPosts(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $texy = $this->createTexyPost($authorId);
        $plain = $this->createPlainPost($authorId);

        // Pořadí je záměrné: core drží výsledek filtru ve statické proměnné.
        self::assertArrayHasKey('post_content_filtered', _wp_post_revision_fields($texy));
        self::assertArrayNotHasKey('post_content_filtered', _wp_post_revision_fields($plain));
        self::assertArrayHasKey('post_content_filtered', _wp_post_revision_fields($texy));
    }

    #[Test]
    public function autosaveCarriesSource(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $this->updateAsForm($post->ID, ['post_content' => 'Uložená verze']);

        foreach ([self::SOURCE, self::SOURCE . "\n\nDruhý autosave \\\\."] as $source) {
            // První volání vytvoří autosave (_wp_put_post_revision), druhé
            // aktualizuje existující (wp_update_post se sloučením řádku).
            $this->store->verify($post->ID);
            $autosaveId = wp_create_post_autosave(wp_slash([
                'post_ID' => $post->ID,
                'post_type' => 'post',
                'post_title' => 'Autosave',
                'content' => $source,
                'excerpt' => '',
            ]));
            $this->store->verify(0);

            self::assertIsInt($autosaveId);
            self::assertSame($source, $this->raw($autosaveId, 'post_content_filtered'));
            $this->assertSafeHtml($this->raw($autosaveId, 'post_content'));
        }

        // Rodič se autosavem nemění.
        self::assertSame('Uložená verze', $this->raw($post->ID, 'post_content_filtered'));
    }

    #[Test]
    public function editorLoadsSourceInsteadOfHtml(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);

        $edit = get_post($post->ID, OBJECT, 'edit');
        self::assertInstanceOf(\WP_Post::class, $edit);
        self::assertSame(format_to_edit(self::SOURCE, user_can_richedit()), $edit->post_content);
    }

    #[Test]
    public function outputWithAndWithoutThePlugin(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);
        $post = get_post($post->ID);
        self::assertInstanceOf(\WP_Post::class, $post);

        $GLOBALS['post'] = $post;
        setup_postdata($post);

        try {
            $active = apply_filters('the_content', $post->post_content);
            self::assertIsString($active);
            self::assertStringContainsString('Za blokem kódu', $active);
            $this->assertSafeHtml($active);

            // „Deaktivace“: hooky pokusu zmizí, WordPress vypíše post_content.
            $this->store->unregister();
            $inactive = apply_filters('the_content', $post->post_content);
            self::assertIsString($inactive);
            $this->assertSafeHtml($inactive);
            self::assertStringNotContainsString('/--code', $inactive, 'Bez pluginu se nesmí vypsat surová Texy syntaxe.');
        } finally {
            wp_reset_postdata();
        }
    }

    private function actAsUntrustedAuthor(): int
    {
        $suffix = strtolower(wp_generate_password(12, false, false));
        $userId = wp_insert_user([
            'user_login' => 'wp_texy_spike_' . $suffix,
            'user_pass' => wp_generate_password(32),
            'user_email' => 'wp_texy_spike_' . $suffix . '@example.com',
            'role' => 'author',
        ]);

        if (is_wp_error($userId)) {
            self::fail('Nepodařilo se vytvořit autora: ' . $userId->get_error_message());
        }

        $this->userIds[] = (int) $userId;
        self::assertFalse(user_can((int) $userId, 'unfiltered_html'));

        wp_set_current_user((int) $userId);
        kses_init();
        self::assertNotFalse(has_filter('content_filtered_save_pre', 'wp_filter_post_kses'));

        return (int) $userId;
    }

    /**
     * Texy příspěvek existuje dřív, než ho formulář uloží (auto-draft s ID).
     */
    private function createTexyPost(int $authorId): \WP_Post
    {
        $post = $this->createPlainPost($authorId);
        update_post_meta($post->ID, FilteredSourceStore::FLAG, 1);

        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_content_filtered' => 'Původní zdroj'], ['ID' => $post->ID]);
        clean_post_cache($post->ID);

        return $post;
    }

    private function createPlainPost(int $authorId): \WP_Post
    {
        $postId = wp_insert_post([
            'post_title' => 'WP Texy spike',
            'post_content' => 'Původní obsah',
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => $authorId,
        ], true);

        if (is_wp_error($postId)) {
            self::fail('Nepodařilo se vytvořit příspěvek: ' . $postId->get_error_message());
        }

        $this->postIds[] = (int) $postId;
        $post = get_post((int) $postId);
        self::assertInstanceOf(\WP_Post::class, $post);

        return $post;
    }

    /**
     * Uložení z formuláře: data jsou slashovaná jako $_POST.
     *
     * @param array<string, string> $fields
     */
    private function updateAsForm(int $postId, array $fields, bool $verify = true): void
    {
        if ($verify) {
            $this->store->verify($postId);
        }

        try {
            $result = wp_update_post(wp_slash(['ID' => $postId, ...$fields]), true);
            self::assertSame($postId, $result);
        } finally {
            $this->store->verify(0);
        }
    }

    private function latestRevision(int $postId): \WP_Post
    {
        $revisions = wp_get_post_revisions($postId, ['posts_per_page' => 1]);
        $revision = reset($revisions);
        self::assertInstanceOf(\WP_Post::class, $revision, 'Chybí revize.');

        return $revision;
    }

    private function raw(int $postId, string $field): string
    {
        clean_post_cache($postId);
        $value = get_post_field($field, $postId, 'raw');
        self::assertIsString($value);

        return $value;
    }

    private function assertSafeHtml(string $html): void
    {
        self::assertDoesNotMatchRegularExpression('/<script\b/i', $html);
        self::assertDoesNotMatchRegularExpression('/<[a-z][^>]*\son[a-z]+\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/(?:href|src)\s*=\s*["\']?\s*javascript:/i', $html);
    }
}
