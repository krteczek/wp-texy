<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WpTexy\Cache;
use WpTexy\Plugin;
use WpTexy\PolicyStore;
use WpTexy\PostMeta;
use WpTexy\Profiles;
use WpTexy\Renderer;
use WpTexy\Settings;

/**
 * Nálezy 6 a 7 z auditu: výjimky mimo render nesmí shodit výstup na 500
 * ani propustit surové HTML a chybový fallback se nesmí kešovat jako úspěch.
 */
final class FailClosedTest extends TestCase
{
    private Plugin $plugin;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['unfiltered_html', 'edit_posts', 'edit_others_posts'],
            2 => ['edit_posts', 'edit_others_posts'],
        ];
        \WpTexyStubs::$kses = [
            'post' => ['p' => true, 'b' => true],
        ];
        $this->plugin = Plugin::instance();
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $this->plugin->restoreTypographyFilters();
        $this->plugin->restoreExtraTypographyFilters();
        $_POST = [];
        \WpTexyStubs::reset();
    }

    private function texyPost(string $content = '**Ahoj** <script>alert(1)</script>', int $authorId = 1): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = 10;
        $post->post_author = $authorId;
        $post->post_content = $content;
        \WpTexyStubs::$post = $post;

        PostMeta::set(10, true);

        return $post;
    }

    private function throwingPolicyFilter(): void
    {
        add_filter('wp_texy_policy', static function (): never {
            throw new RuntimeException('Rozbitý filtr třetí strany.');
        });
    }

    #[Test]
    public function throwingPolicyFilterFallsBackEscapedInContent(): void
    {
        $post = $this->texyPost();
        $this->throwingPolicyFilter();

        $html = $this->plugin->filterContent($post->post_content);

        // Fail-closed politika bez syntaxí: script i značky zůstanou textem.
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<strong>', $html);
    }

    #[Test]
    public function throwingPolicyFilterYieldsFailClosedPolicyAndConfig(): void
    {
        $this->texyPost();
        $this->throwingPolicyFilter();

        $policy = \wp_texy_policy(['post_id' => 10]);
        self::assertSame(Profiles::GUEST, $policy->id);
        self::assertSame([], $policy->allowedSyntax);
        self::assertFalse($policy->allowedTags);

        $config = \wp_texy_config(['post_id' => 10]);
        self::assertSame(Profiles::GUEST, $config['profile_id']);
        self::assertSame([], $config['allowed_syntax']);
    }

    #[Test]
    public function throwingPostTypesFilterYieldsSafeGenericConfig(): void
    {
        $this->texyPost();
        add_filter('wp_texy_post_types', static function (): never {
            throw new RuntimeException('Rozbitý filtr post typů.');
        });

        $config = \wp_texy_config(['post_id' => 10]);

        self::assertSame(Profiles::GUEST, $config['profile_id']);
        self::assertSame([], $config['allowed_syntax']);
        self::assertSame([], $config['post_types']);
        self::assertNull($config['is_texy']);
        // Bez ověřitelné konfigurace se komentářový editor nenabízí.
        self::assertFalse($config['comments']);
        self::assertFalse($config['terms']);
        self::assertSame(\WpTexy\Plugin::MAX_GUEST_SOURCE_LENGTH, $config['guest_source_limit']);
    }

    #[Test]
    public function throwingGrantsFilterKeepsBuiltinProfiles(): void
    {
        $post = $this->texyPost('**Ahoj**');
        add_filter('wp_texy_grants', static function (): never {
            throw new RuntimeException('Rozbitý grants filtr.');
        });

        $html = $this->plugin->filterContent($post->post_content);

        self::assertStringContainsString('<strong>Ahoj</strong>', $html);
    }

    #[Test]
    public function corruptSnapshotWithInvalidUtf8IsFailClosed(): void
    {
        $post = $this->texyPost();
        // Poškozený snapshot nesmí spadnout zpět na trusted politiku autora.
        \WpTexyStubs::$meta[10][PolicyStore::META] = "{\"id\":\"trusted\"\xFF}";

        $policy = \wp_texy_policy(['post_id' => 10]);
        self::assertSame(Profiles::GUEST, $policy->id);
        self::assertSame([], $policy->allowedSyntax);

        $html = $this->plugin->filterContent($post->post_content);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<strong>', $html);
    }

    #[Test]
    public function cacheWriteFailureDoesNotDiscardRenderedHtml(): void
    {
        $post = $this->texyPost('**Ahoj**');
        \WpTexyStubs::$throwOnMetaWriteKeys = [Cache::HTML_META];

        $html = $this->plugin->filterContent($post->post_content);

        self::assertStringContainsString('<strong>Ahoj</strong>', $html);
    }

    #[Test]
    public function cacheReadFailureIsJustAMiss(): void
    {
        $post = $this->texyPost('**Ahoj**');
        \WpTexyStubs::$throwOnMetaReadKeys = [Cache::HTML_META];

        $html = $this->plugin->filterContent($post->post_content);

        self::assertStringContainsString('<strong>Ahoj</strong>', $html);
    }

    #[Test]
    public function throwingPolicyFilterFallsBackInCommentAndExcerpt(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true, 'terms' => true];
        $post = $this->texyPost();
        $post->post_excerpt = '**Vypis** <script>alert(1)</script>';
        $this->throwingPolicyFilter();

        $comment = $this->plugin->filterComment('**ahoj** <script>alert(1)</script>');
        self::assertStringNotContainsString('<script>', $comment);
        self::assertStringNotContainsString('<strong>', $comment);

        $term = $this->plugin->filterTermDescription('**popis** <script>alert(1)</script>');
        self::assertStringNotContainsString('<script>', $term);

        $excerpt = $this->plugin->filterExcerpt($post->post_excerpt);
        self::assertStringContainsString('wp-texy-excerpt', $excerpt);
        self::assertStringNotContainsString('<script>', $excerpt);
    }

    #[Test]
    public function saveDoesNotThrowWhenPolicyStoreFails(): void
    {
        $post = $this->texyPost('Puvodni text.');
        \WpTexyStubs::$currentUserId = 1;
        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::TRUSTED, PolicyStore::forPost(10)?->id);

        // Editor změní obsah, zápis snapshotu jednou selže: uložení nesmí
        // spadnout a starý trusted snapshot nesmí zůstat v platnosti.
        $post->post_content = '<script>alert(1)</script>';
        \WpTexyStubs::$currentUserId = 2;
        \WpTexyStubs::$throwOnceOnMetaWriteKeys = [PolicyStore::META];

        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::GUEST, PolicyStore::forPost(10)?->id);
        $html = \wp_texy_render($post->post_content, ['post_id' => 10]);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function archiveExcerptFallbackIsTruncatedNotWholeSource(): void
    {
        $words = implode(' ', array_fill(0, 200, 'slovo'));
        $post = $this->texyPost($words . ' KONEC_ZDROJE');
        \WpTexyStubs::$isArchive = true;
        \WpTexyStubs::$isSingular = false;
        $this->throwingPolicyFilter();

        $html = $this->plugin->filterContent($post->post_content);

        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('KONEC_ZDROJE', $html);
        self::assertLessThan(1000, strlen($html));
    }

    #[Test]
    public function excerptFallbackTruncatesAndEscapes(): void
    {
        $source = '<script>alert(1)</script> ' . implode(' ', array_fill(0, 100, 'slovo')) . ' KONEC';

        $html = Renderer::excerptFallback($source, 10);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('KONEC', $html);
        self::assertStringContainsString('…', $html);
    }

    #[Test]
    public function renderFailureIsNotCachedAsSuccess(): void
    {
        $post = $this->texyPost('**Ahoj**');
        add_filter('wp_texy_syntaxes', static fn (array $registrars): array => [
            ...$registrars,
            static function (): never {
                throw new RuntimeException('Přechodná chyba registrátoru syntaxe.');
            },
        ]);
        add_filter('wp_texy_syntaxes_fingerprint', static fn (): string => 'v1');

        $html = $this->plugin->filterContent($post->post_content);
        self::assertStringContainsString('wp-texy-fallback', $html);
        self::assertArrayNotHasKey(Cache::HTML_META, \WpTexyStubs::$meta[10] ?? []);

        // Chyba pominula: další request vyrenderuje a teprve úspěch se kešuje.
        \WpTexyStubs::$filters = [];
        $html = $this->plugin->filterContent($post->post_content);
        self::assertStringContainsString('<strong>Ahoj</strong>', $html);
        self::assertArrayHasKey(Cache::HTML_META, \WpTexyStubs::$meta[10] ?? []);
    }

    #[Test]
    public function oversizedSourceFallbackIsNotCached(): void
    {
        $post = $this->texyPost(str_repeat('a', Renderer::MAX_SOURCE_LENGTH + 1));

        self::assertFalse($this->plugin->ensurePolicy(10));
        self::assertArrayNotHasKey(Cache::HTML_META, \WpTexyStubs::$meta[10] ?? []);
        self::assertSame($post->ID, 10);
    }

    #[Test]
    public function rebuildCountsOnlyActuallyCachedPosts(): void
    {
        $this->texyPost('**Ahoj**');
        // Druhý příspěvek v seznamu neexistuje / nejde přebudovat.
        \WpTexyStubs::$postIds = [10, 999];

        self::assertSame(1, $this->plugin->rebuildCache());
        self::assertArrayHasKey(Cache::HTML_META, \WpTexyStubs::$meta[10] ?? []);
    }

    #[Test]
    public function rebuildDoesNotCountFailedRender(): void
    {
        $this->texyPost(str_repeat('a', Renderer::MAX_SOURCE_LENGTH + 1));
        \WpTexyStubs::$postIds = [10];

        self::assertSame(0, $this->plugin->rebuildCache());
    }

    #[Test]
    public function segmentsShareCacheWithoutThrashing(): void
    {
        $post = $this->texyPost("Prvni stranka.\n\n<!--nextpage-->\n\nDruha stranka.");

        $first = $this->plugin->filterContent('Prvni stranka.');
        $second = $this->plugin->filterContent('Druha stranka.');
        $whole = $this->plugin->filterContent($post->post_content);

        self::assertStringContainsString('Prvni stranka', $first);
        self::assertStringContainsString('Druha stranka', $second);
        self::assertStringContainsString('Prvni stranka', $whole);
        // Všechny tři segmenty drží vlastní slot; žádný nepřepsal jiný.
        self::assertCount(3, $this->plugin->cache()->storedFingerprints(10));
    }
}
