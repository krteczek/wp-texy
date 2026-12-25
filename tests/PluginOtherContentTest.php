<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;
use WpTexy\PostMeta;
use WpTexy\Settings;

/**
 * Komentáře, popisy termínů, RSS výňatky a typografie ve feedech.
 */
final class PluginOtherContentTest extends TestCase
{
    private Plugin $plugin;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['edit_posts'],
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

    private function texyPost(int $id = 10): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_author = 1;
        $post->post_content = 'Prvni odstavec.';
        \WpTexyStubs::$post = $post;

        PostMeta::set($id, true);

        return $post;
    }

    #[Test]
    public function commentsAreUntouchedByDefault(): void
    {
        self::assertSame('**ahoj**', $this->plugin->filterComment('**ahoj**'));
    }

    #[Test]
    public function commentsAreRenderedWhenEnabled(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];

        $html = $this->plugin->filterComment('**ahoj**');

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
    }

    #[Test]
    public function commentSourceAtomicTagsSurviveSaveAndRender(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];

        // WordPress 7.2 wp_kses() removes atomic elements (textarea,
        // script, …) together with their content on save. The stored
        // form encodes their `<`, so the source between the tags
        // survives and stays safe even without the plugin.
        $source = "- Rozšíří `<textarea>` o editor.\n- Další položka\n\n"
            . "Před <script>alert(1)</script> a <iframe>obsah</iframe> po";
        $stored = $this->plugin->protectCommentSource($source);

        self::assertStringContainsString('&lt;textarea>', $stored);
        self::assertStringContainsString('&lt;script>alert(1)&lt;/script>', $stored);
        self::assertStringContainsString('&lt;iframe>obsah&lt;/iframe>', $stored);
        self::assertStringNotContainsString('<textarea>', $stored);
        self::assertStringNotContainsString('<script>', $stored);
        // Editing and re-saving must not double-encode.
        self::assertSame($stored, $this->plugin->protectCommentSource($stored));

        $html = $this->plugin->filterComment($stored);

        self::assertStringContainsString('Další položka', $html);
        self::assertStringContainsString('alert(1)', $html);
        self::assertStringContainsString('obsah', $html);
        // The tag shows as text, also inside the code span — not as
        // the stored entity and never as raw HTML.
        self::assertStringContainsString('<code>&lt;textarea&gt;</code>', $html);
        self::assertStringNotContainsString('&amp;lt;', $html);
        self::assertStringNotContainsString('<textarea>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<iframe>', $html);
    }

    #[Test]
    public function commentPhpCodeBlockSurvivesSaveAndRender(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];

        // Petr's live comment: KSES read `<?php … <script>` as one
        // bogus tag and ate the beginning of the code block, and the
        // arrows it encoded as `-&gt;` rendered double-escaped.
        $source = "/--code php\n<?php\nrequire __DIR__ . '/vendor/autoload.php';\n\n"
            . "\$texy = new Texy\\Texy();\n"
            . "// instance Texy povoluje raw HTML včetně <script>, libovolné třídy\n"
            . "Texy\\Configurator::safeMode(\$texy, true);\n\n"
            . "\$attributes = Texyla\\editor()->getAttributes(\$texy);\n?>\n\\--";
        $protected = $this->plugin->protectCommentSource($source);

        self::assertStringContainsString('&lt;?php', $protected);
        self::assertStringContainsString('&lt;script>', $protected);
        self::assertStringNotContainsString('<?php', $protected);
        self::assertStringNotContainsString('<script>', $protected);
        // Editing and re-saving the stored form must not double-encode.
        self::assertSame($protected, $this->plugin->protectCommentSource($protected));

        // The save-time KSES chain encodes every remaining `>` (and a
        // bare `&`) as an entity; that is the stored form.
        $stored = strtr($protected, ['>' => '&gt;', '& ' => '&amp; ']);
        $html = $this->plugin->filterComment($stored);

        self::assertStringContainsString('<code>&lt;?php', $html);
        self::assertStringContainsString("require __DIR__ . '/vendor/autoload.php';", $html);
        self::assertStringContainsString('&lt;script&gt;, libovolné třídy', $html);
        self::assertStringContainsString('Texyla\\editor()-&gt;getAttributes', $html);
        self::assertStringContainsString("?&gt;</code>", $html);
        self::assertStringNotContainsString('&amp;gt;', $html);
        self::assertStringNotContainsString('&amp;lt;', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function commentSourceIsUntouchedWhenCommentsAreDisabled(): void
    {
        $source = 'Před <textarea>obsah</textarea> po';

        self::assertSame($source, $this->plugin->protectCommentSource($source));
    }

    #[Test]
    public function termDescriptionAtomicTagsSurviveSaveAndRender(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['terms' => true];

        $stored = $this->plugin->protectTermDescriptionSource(
            'Před <textarea>obsah uvnitř</textarea> po',
        );

        self::assertStringContainsString('&lt;textarea>obsah uvnitř&lt;/textarea>', $stored);

        $html = $this->plugin->filterTermDescription($stored, 5, 'category');

        self::assertStringContainsString('obsah', $html);
        self::assertStringContainsString('&lt;textarea&gt;', $html);
        self::assertStringNotContainsString('<textarea>', $html);
    }

    #[Test]
    public function commentLinksAreNofollow(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];

        $html = $this->plugin->filterComment('"odkaz":https://example.com');

        self::assertStringContainsString('href="https://example.com"', $html);
        self::assertStringContainsString('nofollow', $html);
    }

    private function pendingComment(int $id = 63): \stdClass
    {
        $comment = new \stdClass();
        $comment->comment_ID = $id;
        $comment->comment_approved = '0';

        return $comment;
    }

    #[Test]
    public function pendingCommentPreviewRestoresFormattingWithoutLinks(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];
        $comment = $this->pendingComment();

        $html = $this->plugin->filterComment("**ahoj**\n\n\"odkaz\":https://example.com/spam", $comment);

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
        self::assertStringContainsString('href="https://example.com/spam"', $html);

        // Klasické téma: Walker_Comment na prioritě 40 odstraní všechny značky.
        $stripped = strip_tags($html);
        $preview = $this->plugin->restorePendingComment($stripped, $comment);

        self::assertStringContainsString('<strong>ahoj</strong>', $preview);
        self::assertStringContainsString('odkaz', $preview);
        // Neschválený komentář nesmí mít klikatelný odkaz.
        self::assertStringNotContainsString('<a ', $preview);
        self::assertStringNotContainsString('href=', $preview);
    }

    #[Test]
    public function pendingCommentBlockRestoresFormattingWithoutLinks(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];
        $comment = $this->pendingComment();

        $html = $this->plugin->filterComment("**ahoj**\n\n\"odkaz\":https://example.com/spam", $comment);

        // Blokové téma: blok odstraní značky až po comment_text řetězci
        // a výsledek obalí poznámkou o moderaci.
        $blockContent = '<div class="wp-block-comment-content">'
            . '<p><em class="comment-awaiting-moderation">Your comment is awaiting moderation.</em></p>'
            . strip_tags($html)
            . '</div>';
        $block = new \stdClass();
        $block->context = ['commentId' => 63];

        $preview = $this->plugin->filterPendingCommentBlock($blockContent, [], $block);

        self::assertStringStartsWith('<div class="wp-block-comment-content">', $preview);
        self::assertStringContainsString('comment-awaiting-moderation', $preview);
        self::assertStringContainsString('<strong>ahoj</strong>', $preview);
        self::assertStringNotContainsString('<a ', $preview);
        self::assertStringNotContainsString('href=', $preview);
        self::assertStringEndsWith('</div>', $preview);
    }

    #[Test]
    public function pendingCommentPreviewSurvivesWpautopAfterStripAndSecondPass(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];
        $comment = $this->pendingComment(66);
        $source = "**Tučný text** a \"odkaz\":https://example.com/spam\n\n"
            . "- odrážka\n- druhá\n\n"
            . "1) první\n2) druhá\n\n"
            . "/--code php\necho \"Ahoj\";\n\\--";

        $html = $this->plugin->filterComment($source, $comment);

        self::assertStringContainsString('<strong>Tučný text</strong>', $html);
        self::assertStringContainsString('<li>odrážka</li>', $html);
        self::assertStringContainsString('<pre', $html);

        // Živý Laragon scénář: core odstraní značky a wpautop nad holým
        // textem nechá odstavce. Samotné <p> nesmí obnovu zablokovat.
        $stripped = strip_tags($html);
        $autop = '<p>' . str_replace("\n\n", "</p>\n<p>", trim($stripped)) . '</p>';
        $preview = $this->plugin->restorePendingComment($autop, $comment);

        self::assertStringContainsString('<strong>Tučný text</strong>', $preview);
        self::assertStringContainsString('<li>odrážka</li>', $preview);
        self::assertStringContainsString('<pre', $preview);
        self::assertStringContainsString('echo', $preview);
        self::assertStringNotContainsString('<a ', $preview);
        self::assertStringNotContainsString('href=', $preview);

        // Druhý průchod řetězcem nad už ořezaným textem nesmí uložené
        // plné HTML přepsat degradovaným renderem bez formátování.
        $this->plugin->filterComment($stripped, $comment);

        $blockContent = "\n<div class=\"wp-block-comment-content\">"
            . '<p><em class="comment-awaiting-moderation">Váš komentář čeká na schválení.</em></p>'
            . $autop
            . "</div>\n";
        $block = new \stdClass();
        $block->context = ['commentId' => 66];
        $blockPreview = $this->plugin->filterPendingCommentBlock($blockContent, [], $block);

        self::assertStringContainsString('<strong>Tučný text</strong>', $blockPreview);
        self::assertStringContainsString('<li>odrážka</li>', $blockPreview);
        self::assertStringContainsString('<pre', $blockPreview);
        self::assertStringContainsString('comment-awaiting-moderation', $blockPreview);
        self::assertStringNotContainsString('<a ', $blockPreview);
        self::assertStringNotContainsString('href=', $blockPreview);
    }

    #[Test]
    public function pendingCommentPreviewIsUntouchedWhenPendingLinksAreShown(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];
        \WpTexyStubs::$commenter = ['comment_author' => 'Tester'];
        $comment = $this->pendingComment();

        $html = $this->plugin->filterComment('**ahoj**', $comment);

        // Se souhlasem s cookies core značky neodstraňuje; nic neobnovujeme.
        self::assertSame($html, $this->plugin->restorePendingComment($html, $comment));

        $block = new \stdClass();
        $block->context = ['commentId' => 63];
        $blockContent = '<div>' . $html . '</div>';

        self::assertSame($blockContent, $this->plugin->filterPendingCommentBlock($blockContent, [], $block));
    }

    #[Test]
    public function approvedCommentIsNotRestored(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];
        $comment = $this->pendingComment();
        $comment->comment_approved = '1';

        $html = $this->plugin->filterComment('**ahoj**', $comment);
        $stripped = strip_tags($html);

        self::assertSame($stripped, $this->plugin->restorePendingComment($stripped, $comment));
    }

    #[Test]
    public function makeClickableIsRemovedFromCommentsWhenEnabled(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true];

        $this->plugin->disableExtraTypographyFilters(true);
        $this->plugin->restoreExtraTypographyFilters();

        // Odebrané filtry se při obnově přidají zpět; vrátit se mohl jen ten, který se odebral.
        $callbacks = array_column(\WpTexyStubs::$filters['comment_text'] ?? [], 'callback');

        self::assertContains('make_clickable', $callbacks);
    }

    #[Test]
    public function makeClickableStaysWhenCommentsAreDisabled(): void
    {
        $this->plugin->disableExtraTypographyFilters(true);
        $this->plugin->restoreExtraTypographyFilters();

        $callbacks = array_column(\WpTexyStubs::$filters['comment_text'] ?? [], 'callback');

        self::assertNotContains('make_clickable', $callbacks);
    }

    #[Test]
    public function tooLongGuestContentIsNotRendered(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['comments' => true, 'terms' => true];

        // Patologický komentář se nerenderuje při každém zobrazení;
        // vypíše se escapovaný jako text.
        $source = str_repeat('**a** .{x} ', 2000);

        self::assertGreaterThan(Plugin::MAX_GUEST_SOURCE_LENGTH, strlen($source));

        $comment = $this->plugin->filterComment($source);
        $term = $this->plugin->filterTermDescription($source, 5, 'category');

        self::assertStringContainsString('wp-texy-fallback', $comment);
        self::assertStringNotContainsString('<strong>', $comment);
        self::assertStringContainsString('wp-texy-fallback', $term);
        self::assertStringNotContainsString('<strong>', $term);
    }

    #[Test]
    public function termDescriptionsAreRenderedWhenEnabled(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['terms' => true];

        $html = $this->plugin->filterTermDescription('**ahoj**', 5, 'category');

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
    }

    #[Test]
    public function rssExcerptUsesTexySource(): void
    {
        $post = $this->texyPost();
        $post->post_excerpt = '**ahoj**';

        $html = $this->plugin->filterExcerptRss('fallback');

        self::assertStringStartsWith('<p class="wp-texy-excerpt">', $html);
        self::assertStringContainsString('ahoj', $html);
        self::assertStringNotContainsString('**', $html);
    }

    #[Test]
    public function excerptIsCachedPerPost(): void
    {
        $post = $this->texyPost();
        $post->post_excerpt = '**ahoj** svete';

        $renders = 0;
        add_filter('wp_texy_syntaxes', static function (array $registrars) use (&$renders): array {
            $registrars[] = static function () use (&$renders): void {
                $renders++;
            };

            return $registrars;
        });
        add_filter('wp_texy_syntaxes_fingerprint', static fn (): string => 'v1');

        $first = $this->plugin->filterExcerptRss('fallback');
        $second = $this->plugin->filterExcerptRss('fallback');

        self::assertSame($first, $second);
        // Druhý výpis jde z cache slotu, Texy se znovu nespouští.
        self::assertSame(1, $renders);
    }

    #[Test]
    public function feedTypographyIsRemovedForOtherContent(): void
    {
        $post = $this->texyPost();
        \WpTexyStubs::$isFeed = true;
        \WpTexyStubs::$isSingular = false;

        $this->plugin->disableTypographyFilters();

        \WpTexyStubs::$wptexturizeCalls = 0;
        \WpTexyStubs::$wpautopCalls = 0;

        PostMeta::set($post->ID, false);
        $html = $this->plugin->filterContent('<p>Text</p>');
        $html = $this->plugin->texturizeOtherContent($html);
        $this->plugin->applyRemovedWpautop($html);

        self::assertSame(1, \WpTexyStubs::$wptexturizeCalls);
        self::assertSame(1, \WpTexyStubs::$wpautopCalls);
    }
}
