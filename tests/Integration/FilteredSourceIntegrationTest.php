<?php

declare(strict_types=1);

namespace WpTexy\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;

/**
 * Produkční model: zdroj v post_content_filtered, bezpečné HTML
 * v post_content. Ověřuje na skutečném WordPressu jako autor bez
 * unfiltered_html: KSES, revize (vč. obnovení a autosave), slashování,
 * REST texy_source, migraci legacy příspěvků a more/nextpage segmenty.
 */
final class FilteredSourceIntegrationTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        if (!defined('WP_TEXY_INTEGRATION_AVAILABLE') || WP_TEXY_INTEGRATION_AVAILABLE !== true) {
            return;
        }

        $_POST = [];
        Plugin::instance()->maybeDisableKses();
        // Safety net only: REST dispatches restore the typography
        // filters themselves (rest_request_after_callbacks).
        Plugin::instance()->restoreTypographyFilters();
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
    public function plainPostFilteredFieldStaysUnderKses(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createPlainPost($authorId);

        wp_update_post(wp_slash([
            'ID' => $post->ID,
            'post_content_filtered' => self::SOURCE,
        ]));

        $stored = $this->raw($post->ID, 'post_content_filtered');
        self::assertStringNotContainsString('<script>', $stored);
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
            $this->beginFormRequest($post->ID);
            $autosaveId = wp_create_post_autosave(wp_slash([
                'post_ID' => $post->ID,
                'post_type' => 'post',
                'post_title' => 'Autosave',
                'content' => $source,
                'excerpt' => '',
            ]));
            $this->endFormRequest();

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

            // Bez pluginu WordPress vypíše post_content: bezpečné HTML.
            $inactive = $post->post_content;
            self::assertIsString($inactive);
            $this->assertSafeHtml($inactive);
            self::assertStringNotContainsString('/--code', $inactive, 'Bez pluginu se nesmí vypsat surová Texy syntaxe.');
        } finally {
            wp_reset_postdata();
        }
    }

    #[Test]
    public function restCreateWithTexySourceWithoutId(): void
    {
        $authorId = $this->actAsUntrustedAuthor();

        $request = new \WP_REST_Request('POST', '/wp/v2/posts');
        $request->set_param('title', 'REST Texy');
        $request->set_param('status', 'publish');
        $request->set_param('texy_source', self::SOURCE);
        $response = rest_do_request($request);
        $data = $response->get_data();

        self::assertSame(201, $response->get_status(), wp_json_encode($data) ?: '');
        self::assertIsArray($data);
        $postId = (int) $data['id'];
        $this->postIds[] = $postId;

        self::assertSame(1, (int) get_post_meta($postId, '_wp_texy', true));
        self::assertSame(self::SOURCE, $this->raw($postId, 'post_content_filtered'));
        $this->assertSafeHtml($this->raw($postId, 'post_content'));
        // content.raw je bezpečné HTML, zdroj je ve vlastním poli.
        self::assertStringNotContainsString('<script>', $data['content']['raw']);
        self::assertSame(self::SOURCE, $data['texy_source']);

        // Anonym zdroj nevidí.
        wp_set_current_user(0);
        $read = rest_do_request(new \WP_REST_Request('GET', '/wp/v2/posts/' . $postId));
        $readData = $read->get_data();
        self::assertIsArray($readData);
        self::assertNull($readData['texy_source'] ?? null);
        wp_set_current_user($authorId);

        // REST úprava jen content: zdroj má přednost, HTML se přegeneruje.
        $update = new \WP_REST_Request('POST', '/wp/v2/posts/' . $postId);
        $update->set_param('content', '<script>alert(9)</script>cizi');
        $updated = rest_do_request($update);
        self::assertSame(200, $updated->get_status());
        self::assertSame(self::SOURCE, $this->raw($postId, 'post_content_filtered'));
        $this->assertSafeHtml($this->raw($postId, 'post_content'));
        self::assertStringNotContainsString('cizi', $this->raw($postId, 'post_content'));
    }

    #[Test]
    public function migrationConvertsLegacyPostIdempotently(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createPlainPost($authorId);
        update_post_meta($post->ID, '_wp_texy', 1);

        global $wpdb;
        $wpdb->update($wpdb->posts, [
            'post_content' => self::SOURCE,
            'post_content_filtered' => '',
        ], ['ID' => $post->ID]);
        clean_post_cache($post->ID);

        $plugin = Plugin::instance();
        $dry = $plugin->migrateFilteredSource(false);
        self::assertContains($post->ID, $dry['ids']);
        self::assertSame(0, $dry['converted']);
        self::assertSame('', $this->raw($post->ID, 'post_content_filtered'));

        $applied = $plugin->migrateFilteredSource(true);
        self::assertContains($post->ID, $applied['ids']);
        self::assertGreaterThanOrEqual(1, $applied['converted']);
        self::assertSame(self::SOURCE, $this->raw($post->ID, 'post_content_filtered'));
        $this->assertSafeHtml($this->raw($post->ID, 'post_content'));

        $again = $plugin->migrateFilteredSource(true);
        self::assertNotContains($post->ID, $again['ids']);
    }

    #[Test]
    public function moreAndNextpageSegmentsRenderFromSource(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $source = "**Teaser**\n\n<!--more-->\n\nBody **b**\n\n<!--nextpage-->\n\nPage2 **c**";
        $this->updateAsForm($post->ID, ['post_content' => $source]);

        $fallback = $this->raw($post->ID, 'post_content');
        self::assertStringContainsString('<!--more-->', $fallback);
        self::assertStringContainsString('<!--nextpage-->', $fallback);

        $stored = get_post($post->ID);
        self::assertInstanceOf(\WP_Post::class, $stored);
        $GLOBALS['post'] = $stored;
        setup_postdata($stored);

        try {
            [$page1, $page2] = explode('<!--nextpage-->', $fallback, 2);
            [$teaser] = explode('<!--more-->', $page1, 2);

            $teaserHtml = apply_filters('the_content', $teaser);
            self::assertIsString($teaserHtml);
            self::assertStringContainsString('<strong>Teaser</strong>', $teaserHtml);
            self::assertStringNotContainsString('Body', $teaserHtml);

            $page2Html = apply_filters('the_content', $page2);
            self::assertIsString($page2Html);
            self::assertStringContainsString('<strong>c</strong>', $page2Html);
        } finally {
            wp_reset_postdata();
        }
    }

    #[Test]
    public function formSaveAppliesContentSavePreOnceAndNotFilteredHook(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);

        $savePre = static fn (string $content): string => $content . "\n[save-pre]";
        $filteredPre = static fn (string $content): string => $content . "\n[filtered-pre]";
        add_filter('content_save_pre', $savePre);
        add_filter('content_filtered_save_pre', $filteredPre);

        try {
            $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);
        } finally {
            remove_filter('content_save_pre', $savePre);
            remove_filter('content_filtered_save_pre', $filteredPre);
        }

        $source = $this->raw($post->ID, 'post_content_filtered');
        // Cizí plugin přes content_save_pre se uplatní právě jednou,
        // KSES zdroj neořízne a content_filtered_save_pre se neuplatní.
        self::assertSame(self::SOURCE . "\n[save-pre]", $source);
        self::assertStringNotContainsString('[filtered-pre]', $source);
        self::assertNotFalse(has_filter('content_save_pre', 'wp_filter_post_kses'), 'KSES musí být po uložení zpět.');
    }

    #[Test]
    public function restReadRestoresTypographyFiltersWithoutManualRestore(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);
        self::assertNotFalse(has_filter('the_content', 'wpautop'));

        // rest_do_request() nevolá rest_post_dispatch; obnova musí
        // proběhnout sama, bez ručního restoreTypographyFilters().
        $response = rest_do_request(new \WP_REST_Request('GET', '/wp/v2/posts/' . $post->ID));
        self::assertSame(200, $response->get_status());
        self::assertNotFalse(has_filter('the_content', 'wpautop'), 'wpautop se po REST čtení nevrátil.');
        self::assertNotFalse(has_filter('the_content', 'wptexturize'), 'wptexturize se po REST čtení nevrátil.');
    }

    #[Test]
    public function restErrorRestoresTypographyFilters(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createTexyPost($authorId);
        $this->updateAsForm($post->ID, ['post_content' => self::SOURCE]);
        wp_update_post(['ID' => $post->ID, 'post_status' => 'draft']);

        wp_set_current_user(0);
        $response = rest_do_request(new \WP_REST_Request('GET', '/wp/v2/posts/' . $post->ID));
        wp_set_current_user($authorId);

        self::assertGreaterThanOrEqual(400, $response->get_status());
        self::assertNotFalse(has_filter('the_content', 'wpautop'));
        self::assertNotFalse(has_filter('the_content', 'wptexturize'));
    }

    #[Test]
    public function nestedRestDispatchKeepsTypographyDisconnectedForOuter(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $outer = $this->createTexyPost($authorId);
        $inner = $this->createTexyPost($authorId);
        $this->updateAsForm($outer->ID, ['post_content' => self::SOURCE]);
        $this->updateAsForm($inner->ID, ['post_content' => self::SOURCE]);

        $afterInner = null;
        $nested = false;
        $nest = static function (mixed $response) use ($inner, &$afterInner, &$nested): mixed {
            if (!$nested) {
                $nested = true;
                // Vnořený dispatch uvnitř handleru vnějšího Texy požadavku.
                rest_do_request(new \WP_REST_Request('GET', '/wp/v2/posts/' . $inner->ID));
                $afterInner = has_filter('the_content', 'wpautop');
            }

            return $response;
        };
        add_filter('rest_prepare_post', $nest);

        try {
            $response = rest_do_request(new \WP_REST_Request('GET', '/wp/v2/posts/' . $outer->ID));
        } finally {
            remove_filter('rest_prepare_post', $nest);
        }

        self::assertSame(200, $response->get_status());
        self::assertFalse($afterInner, 'Vnitřní dispatch nesmí obnovit typografii vnějšímu.');
        self::assertNotFalse(has_filter('the_content', 'wpautop'), 'Po vnějším požadavku musí být wpautop zpět.');
    }

    #[Test]
    public function migrationReportsFailureAndRetriesOnRerun(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $bad = $this->createLegacyPost($authorId);
        $good = $this->createLegacyPost($authorId);
        $empty = $this->createPlainPost($authorId);
        update_post_meta($empty->ID, '_wp_texy', 1);

        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_content' => '', 'post_content_filtered' => ''], ['ID' => $empty->ID]);
        clean_post_cache($empty->ID);

        // Simulace selhaného zápisu: jeden příspěvek se nepřevrátí do
        // nového formátu, dávka přesto pokračuje ostatními.
        $block = static function (array $data, array $postarr) use ($bad): array {
            if ((int) ($postarr['ID'] ?? 0) === $bad->ID) {
                $data['post_content_filtered'] = '';
                $data['post_content'] = wp_slash(self::SOURCE);
            }

            return $data;
        };
        add_filter('wp_insert_post_data', $block, 99, 2);

        try {
            $result = Plugin::instance()->migrateFilteredSource(true);
        } finally {
            remove_filter('wp_insert_post_data', $block, 99);
        }

        self::assertContains($bad->ID, $result['failed']);
        self::assertNotContains($good->ID, $result['failed']);
        self::assertNotContains($empty->ID, $result['ids'], 'Prázdný zdroj není legacy.');
        self::assertSame(self::SOURCE, $this->raw($good->ID, 'post_content_filtered'));

        // Opakované spuštění (jako po přerušení) selhaný příspěvek převede.
        $retry = Plugin::instance()->migrateFilteredSource(true);
        self::assertSame([], $retry['failed']);
        self::assertSame(self::SOURCE, $this->raw($bad->ID, 'post_content_filtered'));
    }

    #[Test]
    public function restoringLegacyRevisionConvertsParent(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $post = $this->createLegacyPost($authorId);

        // Stará revize v původním formátu: zdroj v post_content.
        $revisionId = wp_insert_post(wp_slash([
            'post_title' => 'Stará revize',
            'post_content' => self::SOURCE,
            'post_content_filtered' => '',
            'post_status' => 'inherit',
            'post_type' => 'revision',
            'post_parent' => $post->ID,
            'post_author' => $authorId,
        ]), true);
        self::assertIsInt($revisionId);
        $this->postIds[] = $revisionId;

        Plugin::instance()->migrateFilteredSource(true);
        $restored = wp_restore_post_revision($revisionId);
        self::assertSame($post->ID, $restored);
        self::assertSame(self::SOURCE, $this->raw($post->ID, 'post_content_filtered'));
        $this->assertSafeHtml($this->raw($post->ID, 'post_content'));
    }

    #[Test]
    public function publicSourceApiReadsSourceAndFailsClosed(): void
    {
        $authorId = $this->actAsUntrustedAuthor();
        $texy = $this->createTexyPost($authorId);
        $this->updateAsForm($texy->ID, ['post_content' => self::SOURCE]);
        $plain = $this->createPlainPost($authorId);
        $legacy = $this->createLegacyPost($authorId);

        self::assertSame(self::SOURCE, \wp_texy_source($texy->ID));
        self::assertSame(self::SOURCE, \wp_texy_source($legacy->ID));
        self::assertNull(\wp_texy_source($plain->ID));
        self::assertNull(\wp_texy_source(0));
        self::assertNull(\wp_texy_source(-1));
        self::assertNull(\wp_texy_source(999999999));
    }

    private function createLegacyPost(int $authorId): \WP_Post
    {
        $post = $this->createPlainPost($authorId);
        update_post_meta($post->ID, '_wp_texy', 1);

        global $wpdb;
        $wpdb->update($wpdb->posts, [
            'post_content' => self::SOURCE,
            'post_content_filtered' => '',
        ], ['ID' => $post->ID]);
        clean_post_cache($post->ID);

        return $post;
    }

    private function actAsUntrustedAuthor(): int
    {
        $suffix = strtolower(wp_generate_password(12, false, false));
        $userId = wp_insert_user([
            'user_login' => 'wp_texy_filtered_' . $suffix,
            'user_pass' => wp_generate_password(32),
            'user_email' => 'wp_texy_filtered_' . $suffix . '@example.com',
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
        update_post_meta($post->ID, '_wp_texy', 1);

        global $wpdb;
        $wpdb->update($wpdb->posts, [
            'post_content_filtered' => 'Původní zdroj',
            'post_content' => '<p>Původní zdroj</p>',
        ], ['ID' => $post->ID]);
        clean_post_cache($post->ID);

        return $post;
    }

    private function createPlainPost(int $authorId): \WP_Post
    {
        $postId = wp_insert_post([
            'post_title' => 'WP Texy filtered',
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
     * Uložení z formuláře: data jsou slashovaná jako $_POST, nonce
     * v $_POST ověří Plugin::verifySaveRequest() jako při init.
     *
     * @param array<string, string> $fields
     */
    private function updateAsForm(int $postId, array $fields, bool $verify = true): void
    {
        if ($verify) {
            $this->beginFormRequest($postId);
        }

        try {
            $result = wp_update_post(wp_slash(['ID' => $postId, ...$fields]), true);
            self::assertSame($postId, $result);
        } finally {
            if ($verify) {
                $this->endFormRequest();
            }
        }
    }

    private function beginFormRequest(int $postId): void
    {
        $_POST = [
            '_wp_texy' => '1',
            'post_ID' => (string) $postId,
            'wp_texy_nonce' => wp_create_nonce('wp_texy_save_' . $postId),
        ];
        Plugin::instance()->maybeDisableKses();
    }

    private function endFormRequest(): void
    {
        $_POST = [];
        Plugin::instance()->maybeDisableKses();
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
