<?php

declare(strict_types=1);

namespace WpTexy\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Cache;
use WpTexy\Compat\Requirements;
use WpTexy\Plugin;
use WpTexy\Policy;
use WpTexy\PolicyStore;
use WpTexy\Profiles;

/**
 * Integrační testy proti reálnému WordPressu.
 *
 * Vyžadují WP_LOAD_PATH; bez něj se testy přeskočí.
 */
final class PluginIntegrationTest extends TestCase
{
    /** @var list<int> */
    private array $postIds = [];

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
    }

    /**
     * @param array<string, mixed> $args
     */
    private function createPost(string $content, array $args = []): int
    {
        $postId = wp_insert_post([
            'post_title' => 'WP Texy integration',
            'post_content' => wp_slash($content),
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => 1,
            ...$args,
        ], true);

        if (is_wp_error($postId)) {
            self::fail('Nepodařilo se vytvořit příspěvek: ' . $postId->get_error_message());
        }

        update_post_meta((int) $postId, '_wp_texy', 1);
        $this->postIds[] = (int) $postId;

        return (int) $postId;
    }

    /**
     * @return array{singular: mixed, queried_object: mixed, queried_object_id: mixed, post: mixed}
     */
    private function useTexyQuery(int $postId): array
    {
        global $wp_query;

        $post = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $post);

        $previous = [
            'singular' => $wp_query->is_singular,
            'queried_object' => $wp_query->queried_object,
            'queried_object_id' => $wp_query->queried_object_id,
            'post' => $GLOBALS['post'] ?? null,
        ];

        $wp_query->is_singular = true;
        $wp_query->queried_object = $post;
        $wp_query->queried_object_id = $postId;
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        return $previous;
    }

    /**
     * @param array{singular: mixed, queried_object: mixed, queried_object_id: mixed, post: mixed} $previous
     */
    private function restoreQuery(array $previous): void
    {
        global $wp_query;

        $wp_query->is_singular = $previous['singular'];
        $wp_query->queried_object = $previous['queried_object'];
        $wp_query->queried_object_id = $previous['queried_object_id'];
        $GLOBALS['post'] = $previous['post'];
    }

    #[Test]
    public function pluginApiIsAvailable(): void
    {
        self::assertTrue(function_exists('wp_texy_policy'));
        self::assertTrue(function_exists('wp_texy_effective_policy'));
        self::assertTrue(function_exists('wp_texy_render'));
        self::assertTrue(function_exists('wp_texy_config'));

        $postId = $this->createPost('**ahoj**');
        $policy = wp_texy_effective_policy($postId, get_current_user_id());

        self::assertInstanceOf(Policy::class, $policy);
        self::assertTrue($policy->syntaxEnabled('phrase/strong'));
    }

    #[Test]
    public function throwingPolicyFilterOnSaveStoresStrictestSnapshotAndDropsCache(): void
    {
        $postId = $this->createPost('Puvodni text.');
        Plugin::instance()->ensurePolicyOnSave($postId);

        // Cache je nahřátá, snapshot existuje; uložení se změnou obsahu
        // a házejícím filtrem nesmí nechat v platnosti ani jedno.
        self::assertNotSame('', get_post_meta($postId, Cache::HTML_META, true));

        $throwingFilter = static function (Policy $policy, array $context): Policy {
            if (isset($context['saver_id'])) {
                throw new \RuntimeException('boom');
            }

            return $policy;
        };
        add_filter('wp_texy_policy', $throwingFilter, 10, 2);

        $previousUserId = get_current_user_id();

        try {
            // Ukládající musí být skutečný přihlášený uživatel, jinak se
            // větev se saver filtrem v ensurePolicy vůbec neprovede.
            wp_set_current_user(1);
            wp_update_post([
                'ID' => $postId,
                'post_content' => wp_slash('Zmeneny **text**.'),
            ]);
        } finally {
            wp_set_current_user($previousUserId);
            remove_filter('wp_texy_policy', $throwingFilter, 10);
        }

        $snapshot = PolicyStore::forPost($postId);

        self::assertInstanceOf(Policy::class, $snapshot);
        self::assertSame(Profiles::GUEST, $snapshot->id);
        self::assertSame([], $snapshot->allowedSyntax);
        self::assertFalse($snapshot->allowedTags);
        self::assertSame('', get_post_meta($postId, Cache::HTML_META, true));
    }

    #[Test]
    public function texyPostRendersThroughTheContentFilter(): void
    {
        $postId = $this->createPost('**ahoj**');
        $post = get_post($postId);

        self::assertInstanceOf(\WP_Post::class, $post);

        $GLOBALS['post'] = $post;
        setup_postdata($post);

        $html = apply_filters('the_content', $post->post_content);

        wp_reset_postdata();

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
    }

    #[Test]
    public function passwordProtectedPostDoesNotLeakContent(): void
    {
        $postId = $this->createPost('TAJNY OBSAH', ['post_password' => 'secret']);
        $post = get_post($postId);

        self::assertInstanceOf(\WP_Post::class, $post);

        $GLOBALS['post'] = $post;
        setup_postdata($post);

        $content = apply_filters('the_content', get_the_content());

        wp_reset_postdata();

        self::assertStringNotContainsString('TAJNY OBSAH', $content);
        self::assertStringContainsString('post-password-form', $content);
    }

    #[Test]
    public function cacheKeepsBackslashes(): void
    {
        $source = 'C:\\Users\\foo a \\d+';
        $postId = $this->createPost($source);

        Plugin::instance()->ensurePolicy($postId);

        // Záznam cache je JSON se sloty otisk => HTML (formát 4).
        $record = get_post_meta($postId, '_wp_texy_html', true);

        self::assertIsString($record);

        $decoded = json_decode($record, true);

        self::assertIsArray($decoded);
        self::assertIsArray($decoded['e'] ?? null);
        self::assertNotEmpty($decoded['e']);

        foreach ($decoded['e'] as $html) {
            self::assertIsString($html);
            self::assertStringContainsString('C:\\Users\\foo', $html);
        }
    }

    #[Test]
    public function saverWithoutUnfilteredHtmlCannotStoreScriptInTrustedPost(): void
    {
        $postId = $this->createPost('Puvodni text.');
        Plugin::instance()->ensurePolicyOnSave($postId);

        $saverId = wp_insert_user([
            'user_login' => 'wp-texy-saver-' . $postId,
            'user_pass' => wp_generate_password(),
            'role' => 'author',
        ]);
        self::assertIsInt($saverId);

        $previousUserId = get_current_user_id();

        try {
            // Autor role nemá unfiltered_html; ukládá do příspěvku admina.
            wp_set_current_user($saverId);
            wp_update_post([
                'ID' => $postId,
                'post_content' => wp_slash('<script>alert(1)</script>'),
            ]);
        } finally {
            wp_set_current_user($previousUserId);
            wp_delete_user($saverId);
        }

        self::assertSame(Profiles::AUTHOR, wp_texy_policy(['post_id' => $postId])->id);

        $html = wp_texy_render('<script>alert(1)</script>', ['post_id' => $postId]);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function programmaticSaveWithoutUserNarrowsTrustedSnapshotToGuest(): void
    {
        // Autor je admin (trusted), snapshot trusted.
        $postId = $this->createPost('Puvodni text.');
        $previousUserId = get_current_user_id();

        try {
            wp_set_current_user(1);
            Plugin::instance()->ensurePolicyOnSave($postId);
            self::assertSame(Profiles::TRUSTED, PolicyStore::forPost($postId)?->id);

            // Změna obsahu bez přihlášeného uživatele (cron, import):
            // ukládající je guest, stejně jako hlásí effective policy.
            wp_set_current_user(0);
            self::assertSame(Profiles::GUEST, wp_texy_effective_policy($postId, 0)->id);

            wp_update_post([
                'ID' => $postId,
                'post_content' => wp_slash('<script>alert(1)</script>'),
            ]);
        } finally {
            wp_set_current_user($previousUserId);
        }

        self::assertSame(Profiles::GUEST, PolicyStore::forPost($postId)?->id);
        $html = wp_texy_render('<script>alert(1)</script>', ['post_id' => $postId]);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function emergencySanitizerStripsScriptFromTexyPost(): void
    {
        $postId = $this->createPost('<script>alert(1)</script><p>Text</p>');
        $post = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $post);

        $GLOBALS['post'] = $post;
        setup_postdata($post);

        try {
            $html = Requirements::emergencyContent($post->post_content);
        } finally {
            wp_reset_postdata();
        }

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('Text', $html);
    }

    #[Test]
    public function configReportsPostSnapshot(): void
    {
        $postId = $this->createPost('**ahoj**');

        Plugin::instance()->ensurePolicy($postId);

        $config = wp_texy_config(['post_id' => $postId]);

        self::assertTrue($config['is_texy']);
        self::assertArrayHasKey('allowed_syntax', $config);
        self::assertArrayHasKey('render_config', $config);
    }

    #[Test]
    public function commentsAndTermsAreRenderedWithoutDoubleFormatting(): void
    {
        $postId = $this->createPost('Text');
        $commentId = (int) wp_insert_comment([
            'comment_post_ID' => $postId,
            'comment_author' => 'Tester',
            'comment_author_email' => 'tester@example.com',
            'comment_content' => "**ahoj**\n\nsvete",
            'comment_approved' => 1,
        ]);

        $term = wp_insert_term('WP Texy integration term', 'category', [
            'description' => "**ahoj**\n\nsvete",
        ]);

        self::assertFalse(is_wp_error($term));

        $termId = (int) $term['term_id'];
        $settingsFilter = static fn (): array => ['comments' => true, 'terms' => true];
        add_filter('pre_option_wp_texy_settings', $settingsFilter);
        Plugin::instance()->disableExtraTypographyFilters(true);

        try {
            ob_start();
            comment_text($commentId);
            $commentHtml = (string) ob_get_clean();
            $termHtml = term_description($termId, 'category');
        } finally {
            remove_filter('pre_option_wp_texy_settings', $settingsFilter);
            Plugin::instance()->restoreExtraTypographyFilters();
            wp_delete_comment($commentId, true);
            wp_delete_term($termId, 'category');
        }

        self::assertStringContainsString('<strong>ahoj</strong>', $commentHtml);
        self::assertStringNotContainsString('<br', $commentHtml);
        self::assertSame(2, substr_count($commentHtml, '<p>'));

        self::assertStringContainsString('<strong>ahoj</strong>', $termHtml);
        self::assertStringNotContainsString('<br', $termHtml);
        self::assertSame(2, substr_count($termHtml, '<p>'));
    }

    #[Test]
    public function commentUrlIsLinkedByTexyAndNotMangledByMakeClickable(): void
    {
        $postId = $this->createPost('Text');
        $commentId = (int) wp_insert_comment([
            'comment_post_ID' => $postId,
            'comment_author' => 'Tester',
            'comment_author_email' => 'tester@example.com',
            'comment_content' => 'Viz https://example.com/clanek ok',
            'comment_approved' => 1,
        ]);

        $settingsFilter = static fn (): array => ['comments' => true];
        add_filter('pre_option_wp_texy_settings', $settingsFilter);
        Plugin::instance()->disableExtraTypographyFilters(true);

        try {
            ob_start();
            comment_text($commentId);
            $html = (string) ob_get_clean();
        } finally {
            remove_filter('pre_option_wp_texy_settings', $settingsFilter);
            Plugin::instance()->restoreExtraTypographyFilters();
            wp_delete_comment($commentId, true);
        }

        self::assertStringContainsString('href="https://example.com/clanek"', $html);
        self::assertStringNotContainsString('&lt;a', $html);
        self::assertStringContainsString('nofollow', $html);
    }

    #[Test]
    public function pendingCommentPreviewKeepsFormattingWithoutLinks(): void
    {
        $postId = $this->createPost('Text');
        $commentId = (int) wp_insert_comment([
            'comment_post_ID' => $postId,
            'comment_author' => 'Tester',
            'comment_author_email' => 'tester@example.com',
            'comment_content' => "**ahoj** a \"odkaz\":https://example.com/spam\n\n"
                . "- odrážka\n- druhá\n\n"
                . "/--code php\necho \"Ahoj\";\n\\--",
            'comment_approved' => 0,
        ]);

        $settingsFilter = static fn (): array => ['comments' => true];
        add_filter('pre_option_wp_texy_settings', $settingsFilter);
        Plugin::instance()->disableExtraTypographyFilters(true);
        // Bez cookies komentujícího core odstraňuje značky z náhledu
        // čekajícího komentáře; cookies v testu žádné nejsou.
        $walker = new \Walker_Comment();
        add_filter('comment_text', [$walker, 'filter_comment_text'], 40, 2);

        try {
            // Klasické téma: strip běží uvnitř comment_text řetězce.
            ob_start();
            comment_text($commentId);
            $classicHtml = (string) ob_get_clean();

            // Druhý průchod řetězcem nad textem, ze kterého core značky
            // už odstranil, nesmí uložené plné HTML degradovat.
            $comment = get_comment($commentId);
            self::assertInstanceOf(\WP_Comment::class, $comment);
            $stripped = wp_kses($classicHtml, []);
            apply_filters('comment_text', $stripped, $comment);
            // wpautop nad ořezaným textem nechá odstavce; ani ty nesmí
            // obnovu formátování zablokovat.
            $autopPreview = Plugin::instance()->restorePendingComment(wpautop($stripped), $comment);

            // Blokové téma: strip běží v bloku až po řetězci.
            $parsed = parse_blocks('<!-- wp:comment-content /-->');
            $blockHtml = (new \WP_Block($parsed[0], ['commentId' => $commentId]))->render();
        } finally {
            remove_filter('comment_text', [$walker, 'filter_comment_text'], 40);
            remove_filter('pre_option_wp_texy_settings', $settingsFilter);
            Plugin::instance()->restoreExtraTypographyFilters();
            wp_delete_comment($commentId, true);
        }

        foreach ([$classicHtml, $autopPreview, $blockHtml] as $html) {
            self::assertStringContainsString('<strong>ahoj</strong>', $html);
            self::assertStringContainsString('<li>odrážka</li>', $html);
            self::assertStringContainsString('<pre', $html);
            self::assertStringContainsString('echo', $html);
            self::assertStringContainsString('odkaz', $html);
            self::assertStringNotContainsString('<a ', $html);
            self::assertStringNotContainsString('href=', $html);
            self::assertStringNotContainsString('**ahoj**', $html);
        }

        self::assertStringContainsString('comment-awaiting-moderation', $blockHtml);
    }

    #[Test]
    public function commentAtomicTagsSurviveSaveKsesChain(): void
    {
        // WordPress 7.2 wp_kses() removes atomic elements (textarea,
        // script, …) together with their content. In a Texy comment
        // that ate the whole source between <textarea> and a much
        // later </textarea> on save (Petr's live comment).
        $settingsFilter = static fn (): array => ['comments' => true, 'terms' => true];
        add_filter('pre_option_wp_texy_settings', $settingsFilter);
        kses_init();

        try {
            $source = "- Rozšíří `<textarea>` o editor.\n- Další položka\n\n"
                . "Před <script>alert(1)</script> a <iframe>obsah</iframe> po";
            $stored = (string) apply_filters('pre_comment_content', wp_slash($source));
            $stored = wp_unslash($stored);

            $termStored = (string) apply_filters(
                'pre_term_description',
                'Před <textarea>obsah uvnitř</textarea> po',
            );
        } finally {
            remove_filter('pre_option_wp_texy_settings', $settingsFilter);
        }

        self::assertStringContainsString('Další položka', $stored);
        self::assertStringContainsString('alert(1)', $stored);
        self::assertStringContainsString('obsah', $stored);
        self::assertStringNotContainsString('<textarea>', $stored);
        self::assertStringNotContainsString('<script>', $stored);
        self::assertStringNotContainsString('<iframe>', $stored);
        self::assertStringContainsString('obsah uvnitř', $termStored);
        self::assertStringNotContainsString('<textarea>', $termStored);

        add_filter('pre_option_wp_texy_settings', $settingsFilter);

        try {
            $html = Plugin::instance()->filterComment($stored);
        } finally {
            remove_filter('pre_option_wp_texy_settings', $settingsFilter);
        }

        self::assertStringContainsString('Další položka', $html);
        self::assertStringContainsString('alert(1)', $html);
        self::assertStringContainsString('<code>&lt;textarea&gt;</code>', $html);
        self::assertStringNotContainsString('<textarea>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<iframe>', $html);
    }

    #[Test]
    public function commentPhpCodeBlockSurvivesSaveKsesChain(): void
    {
        // Petr's live comment: KSES read `<?php … <script>` as one
        // bogus tag and ate the beginning of the PHP code block up to
        // the `>` of the <script> mentioned in a PHP comment, and the
        // arrows it stored as `-&gt;` rendered double-escaped.
        $settingsFilter = static fn (): array => ['comments' => true];
        add_filter('pre_option_wp_texy_settings', $settingsFilter);
        kses_init();

        try {
            $source = "/--code php\n<?php\nrequire __DIR__ . '/vendor/autoload.php';\n\n"
                . "\$texy = new Texy\\Texy();\n"
                . "// instance Texy povoluje raw HTML včetně <script>, libovolné třídy\n"
                . "Texy\\Configurator::safeMode(\$texy, true);\n\n"
                . "\$attributes = Texyla\\editor()->getAttributes(\$texy);\n?>\n\\--";
            $stored = wp_unslash((string) apply_filters('pre_comment_content', wp_slash($source)));
            $html = Plugin::instance()->filterComment($stored);
        } finally {
            remove_filter('pre_option_wp_texy_settings', $settingsFilter);
        }

        self::assertStringContainsString("require __DIR__ . '/vendor/autoload.php';", $stored);
        self::assertStringNotContainsString('<?php', $stored);
        self::assertStringNotContainsString('<script>', $stored);

        self::assertStringContainsString('<code>&lt;?php', $html);
        self::assertStringContainsString("require __DIR__ . '/vendor/autoload.php';", $html);
        self::assertStringContainsString('&lt;script&gt;, libovolné třídy', $html);
        self::assertStringContainsString('Texyla\\editor()-&gt;getAttributes', $html);
        self::assertStringContainsString('?&gt;</code>', $html);
        self::assertStringNotContainsString('&amp;gt;', $html);
        self::assertStringNotContainsString('&amp;lt;', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function cacheIsNotUsedWhenCustomSyntaxHasNoFingerprint(): void
    {
        $localeFilter = static fn (): string => 'cs_CZ';
        add_filter('locale', $localeFilter);

        try {
            $postId = $this->createPost('"ahoj"');
            $plugin = Plugin::instance();
            $plugin->ensurePolicy($postId);

            $before = $plugin->cache()->get($postId, (string) $plugin->cache()->storedFingerprint($postId));
            self::assertIsString($before);
            self::assertStringContainsString('„ahoj“', $before);

            $post = get_post($postId);
            self::assertInstanceOf(\WP_Post::class, $post);
            $GLOBALS['post'] = $post;

            $registrar = static function (\Texy\Texy $texy): void {
                $texy->config->typography = false;
            };
            $syntaxFilter = static fn (array $registrars): array => [...$registrars, $registrar];
            add_filter('wp_texy_syntaxes', $syntaxFilter);

            try {
                $html = $plugin->filterContent('"ahoj"');
            } finally {
                remove_filter('wp_texy_syntaxes', $syntaxFilter);
            }

            self::assertNotSame($before, $html);
            self::assertStringContainsString('"ahoj"', $html);
            self::assertStringNotContainsString('„ahoj“', $html);
        } finally {
            remove_filter('locale', $localeFilter);
            wp_reset_postdata();
        }
    }

    #[Test]
    public function changingSyntaxFingerprintInvalidatesCache(): void
    {
        $localeFilter = static fn (): string => 'cs_CZ';
        add_filter('locale', $localeFilter);

        $fingerprint = 'v1';
        $renders = 0;

        $registrar = static function (\Texy\Texy $texy) use (&$renders, &$fingerprint): void {
            $renders++;
            $texy->config->typography = $fingerprint === 'v2';
        };
        $syntaxFilter = static fn (array $registrars): array => [...$registrars, $registrar];
        $fingerprintFilter = static function () use (&$fingerprint): string {
            return $fingerprint;
        };

        add_filter('wp_texy_syntaxes', $syntaxFilter);
        add_filter('wp_texy_syntaxes_fingerprint', $fingerprintFilter);

        try {
            $postId = $this->createPost('"ahoj"');
            $plugin = Plugin::instance();

            $post = get_post($postId);
            self::assertInstanceOf(\WP_Post::class, $post);
            $GLOBALS['post'] = $post;

            $first = $plugin->filterContent('"ahoj"');
            self::assertSame(1, $renders);
            self::assertStringNotContainsString('„ahoj“', $first);

            $fingerprintV1 = $plugin->cache()->storedFingerprint($postId);
            self::assertIsString($fingerprintV1);

            $second = $plugin->filterContent('"ahoj"');
            self::assertSame(1, $renders);
            self::assertSame($first, $second);

            $fingerprint = 'v2';
            $third = $plugin->filterContent('"ahoj"');

            self::assertSame(2, $renders);
            self::assertStringContainsString('„ahoj“', $third);
            self::assertNotSame($first, $third);

            $fingerprintV2 = $plugin->cache()->storedFingerprint($postId);
            self::assertIsString($fingerprintV2);
            self::assertNotSame($fingerprintV1, $fingerprintV2);
        } finally {
            remove_filter('wp_texy_syntaxes', $syntaxFilter);
            remove_filter('wp_texy_syntaxes_fingerprint', $fingerprintFilter);
            remove_filter('locale', $localeFilter);
            wp_reset_postdata();
        }
    }

    #[Test]
    public function partialTypographyFiltersDoNotApplyMissingCoreFilter(): void
    {
        $texyId = $this->createPost('Text');
        $otherId = $this->createPost('ahoj -- svete');
        delete_post_meta($otherId, '_wp_texy');

        $previous = $this->useTexyQuery($texyId);
        global $wp_filter;
        $originalHook = clone $wp_filter['the_content'];
        remove_filter('the_content', 'wpautop', 10);

        try {
            Plugin::instance()->disableTypographyFilters();

            $other = get_post($otherId);
            self::assertInstanceOf(\WP_Post::class, $other);
            $GLOBALS['post'] = $other;
            setup_postdata($other);

            $html = apply_filters('the_content', 'ahoj -- svete');

            self::assertMatchesRegularExpression('/(?:—|&#8212;)/', $html);
            self::assertStringNotContainsString('<p>', $html);
        } finally {
            Plugin::instance()->restoreTypographyFilters();
            $wp_filter['the_content'] = $originalHook;
            $this->restoreQuery($previous);
        }
    }

    #[Test]
    public function partialTypographyFiltersDoNotApplyMissingTexturize(): void
    {
        $texyId = $this->createPost('Text');
        $otherId = $this->createPost('ahoj -- svete');
        delete_post_meta($otherId, '_wp_texy');

        $previous = $this->useTexyQuery($texyId);
        global $wp_filter;
        $originalHook = clone $wp_filter['the_content'];
        remove_filter('the_content', 'wptexturize', 10);

        try {
            Plugin::instance()->disableTypographyFilters();

            $other = get_post($otherId);
            self::assertInstanceOf(\WP_Post::class, $other);
            $GLOBALS['post'] = $other;
            setup_postdata($other);

            $html = apply_filters('the_content', 'ahoj -- svete');

            self::assertStringContainsString('<p>', $html);
            self::assertDoesNotMatchRegularExpression('/(?:—|&#8212;)/', $html);
        } finally {
            Plugin::instance()->restoreTypographyFilters();
            $wp_filter['the_content'] = $originalHook;
            $this->restoreQuery($previous);
        }
    }

    #[Test]
    public function texyExcerptDoesNotGetDoubleTypographicFormatting(): void
    {
        $postId = $this->createPost('Text', ['post_excerpt' => '**ahoj**']);
        $post = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $post);
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        Plugin::instance()->disableExtraTypographyFilters(true);

        try {
            $html = apply_filters('the_excerpt', '');
        } finally {
            Plugin::instance()->restoreExtraTypographyFilters();
            wp_reset_postdata();
        }

        self::assertStringContainsString('ahoj', $html);
        self::assertSame(1, substr_count($html, '<p>') + substr_count($html, '<p '));
        self::assertStringNotContainsString('<br', $html);
    }

    #[Test]
    public function nonTexyExcerptStillGetsWordPressTypography(): void
    {
        $postId = $this->createPost('Text', ['post_excerpt' => 'ahoj -- svete']);
        delete_post_meta($postId, '_wp_texy');

        $post = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $post);
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        Plugin::instance()->disableExtraTypographyFilters(true);

        try {
            $html = apply_filters('the_excerpt', 'ahoj -- svete');
        } finally {
            Plugin::instance()->restoreExtraTypographyFilters();
            wp_reset_postdata();
        }

        self::assertMatchesRegularExpression('/(?:—|&#8212;)/', $html);
        self::assertStringContainsString('<p>', $html);
    }

    #[Test]
    public function excerptWrappersKeepCoreFilterOrder(): void
    {
        $postId = $this->createPost('Text', ['post_excerpt' => '[wp_texy_test]']);
        delete_post_meta($postId, '_wp_texy');

        $post = get_post($postId);
        self::assertInstanceOf(\WP_Post::class, $post);
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        add_shortcode('wp_texy_test', static fn (): string => '<span>shortcode</span>');
        Plugin::instance()->disableExtraTypographyFilters(true);

        try {
            global $wp_filter;

            $callbacks = array_keys($wp_filter['the_excerpt']->callbacks[10] ?? []);
            $expected = array_values(array_intersect($callbacks, [
                'wptexturize',
                'convert_smilies',
                'convert_chars',
                'wpautop',
                'shortcode_unautop',
            ]));

            self::assertSame([
                'wptexturize',
                'convert_smilies',
                'convert_chars',
                'wpautop',
                'shortcode_unautop',
            ], $expected);

            $html = do_shortcode(apply_filters('the_excerpt', '[wp_texy_test]'));

            self::assertStringContainsString('<span>shortcode</span>', $html);
            self::assertStringNotContainsString('<p><span>shortcode</span></p>', $html);
        } finally {
            Plugin::instance()->restoreExtraTypographyFilters();
            remove_shortcode('wp_texy_test');
            wp_reset_postdata();
        }
    }

    #[Test]
    public function restoredTypographyFiltersKeepWptexturizeBeforeWpautop(): void
    {
        $postId = $this->createPost('Text');
        $previous = $this->useTexyQuery($postId);
        global $wp_filter;
        $originalHook = clone $wp_filter['the_content'];

        try {
            Plugin::instance()->disableTypographyFilters();
            Plugin::instance()->restoreTypographyFilters();

            $callbacks = array_keys($wp_filter['the_content']->callbacks[10] ?? []);
            $texturize = array_search('wptexturize', $callbacks, true);
            $autop = array_search('wpautop', $callbacks, true);

            self::assertIsInt($texturize);
            self::assertIsInt($autop);
            self::assertLessThan($autop, $texturize);
        } finally {
            $wp_filter['the_content'] = $originalHook;
            $this->restoreQuery($previous);
        }
    }
}
