<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;
use WpTexy\Policy;
use WpTexy\PolicyStore;
use WpTexy\PostMeta;
use WpTexy\RenderConfig;

/**
 * Chování WordPress filtrů, které rozhoduje o bezpečnosti výstupu.
 */
final class PluginContentTest extends TestCase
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

    /**
     * Stejná pořadí a priority, s jakými je filtry registruje Plugin.
     */
    private function applyContent(string $content): string
    {
        add_filter('the_content', [$this->plugin, 'filterContent'], 5);
        add_filter('the_content', [$this->plugin, 'texturizeOtherContent'], 9);

        try {
            return \apply_filters('the_content', $content);
        } finally {
            remove_filter('the_content', [$this->plugin, 'filterContent'], 5);
            remove_filter('the_content', [$this->plugin, 'texturizeOtherContent'], 9);
        }
    }

    #[Test]
    public function explicitExcerptForReadIsSanitized(): void
    {
        $post = $this->texyPost();
        $post->post_excerpt = '<script>alert(1)</script>';

        $excerpt = $this->plugin->filterExcerptForRead($post->post_excerpt, $post);

        self::assertStringNotContainsString('<script>', $excerpt);
    }

    #[Test]
    public function automaticExcerptForReadIsLeftToWordPress(): void
    {
        $post = $this->texyPost();
        $post->post_excerpt = '';

        self::assertSame('', $this->plugin->filterExcerptForRead('', $post));
    }

    #[Test]
    public function passwordProtectedContentIsNotRendered(): void
    {
        $post = $this->texyPost();
        $post->post_excerpt = 'Tajny vypis';
        \WpTexyStubs::$passwordRequired = true;

        $form = '<form class="post-password-form" action="/wp-pass.php">Heslo</form>';
        $placeholder = 'There is no excerpt because this is a protected post.';

        self::assertSame($form, $this->plugin->filterContent($form));
        self::assertSame($placeholder, $this->plugin->filterExcerpt($placeholder));
    }

    #[Test]
    public function contentArgumentIsRenderedInsteadOfWholePost(): void
    {
        $post = $this->texyPost();
        $post->post_content = "Prvni odstavec.\n\n<!--more-->\n\nDruhy odstavec.";

        $html = $this->plugin->filterContent("Prvni odstavec.\n");

        self::assertStringContainsString('Prvni odstavec', $html);
        self::assertStringNotContainsString('Druhy odstavec', $html);
    }

    #[Test]
    public function foreignStringIsNotRenderedAsTexy(): void
    {
        $this->texyPost();

        $foreign = '<div class="widget">**Cizi** text z widgetu</div>';

        self::assertSame($foreign, $this->plugin->filterContent($foreign));
    }

    #[Test]
    public function foreignTexySourceWithoutSetupPostdataIsSanitized(): void
    {
        // Globální příspěvek není Texy; jiný plugin předá uložený zdroj
        // Texy příspěvku přímo do the_content bez setup_postdata().
        $post = new \WP_Post();
        $post->ID = 20;
        $post->post_author = 1;
        $post->post_content = 'Bezpecny obsah.';
        \WpTexyStubs::$post = $post;

        $source = "**Uvod**\n\n<script>alert(2)</script>";
        \wpdb::$result = '10';
        $GLOBALS['wpdb'] = new \wpdb();

        try {
            $filtered = $this->plugin->filterContent($source);
        } finally {
            unset($GLOBALS['wpdb']);
            \wpdb::$result = null;
        }

        self::assertStringNotContainsString('<script>', $filtered);
        self::assertStringContainsString('Uvod', $filtered);
    }

    #[Test]
    public function previewRenderDoesNotWriteCache(): void
    {
        $post = $this->texyPost();
        $post->post_content = '**Nahled** upraveneho obsahu.';
        \WpTexyStubs::$isPreview = true;

        $html = $this->plugin->filterContent($post->post_content);

        self::assertStringContainsString('<strong>Nahled</strong>', $html);
        self::assertSame('', \WpTexyStubs::$meta[10]['_wp_texy_html'] ?? '');
    }

    #[Test]
    public function shortForeignTextOccurringInPostIsNotRendered(): void
    {
        $post = $this->texyPost();
        $post->post_content = 'Prvni odstavec s **tucnym** textem a dalsim obsahem.';

        // Cizí text, který se ve zdroji vyskytuje, ale není celým úsekem zdroje.
        self::assertSame('**tucnym**', $this->plugin->filterContent('**tucnym**'));
    }

    #[Test]
    public function sourcePrefixWithForeignContinuationIsNotRendered(): void
    {
        $post = $this->texyPost();
        $post->post_content = 'Uvodni odstavec, ktery je delsi nez sedesat ctyri bajtu, aby proslo puvodni kontrolou. Dalsi veta.';

        $foreign = substr($post->post_content, 0, 80) . ' <script>alert(1)</script>';

        self::assertGreaterThan(64, strlen(substr($post->post_content, 0, 80)));

        $filtered = $this->plugin->filterContent($foreign);

        self::assertStringContainsString('Uvodni odstavec', $filtered);
        self::assertStringNotContainsString('<script>', $filtered);
    }

    #[Test]
    public function wholePostSourceIsRendered(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod**\n\n<!--more-->\n\nPokracovani.";

        // REST předává filtru rovnou celý post_content.
        $html = $this->plugin->filterContent($post->post_content);

        self::assertStringContainsString('<strong>Uvod</strong>', $html);
    }

    #[Test]
    public function genuineMoreLinkInArchiveGivesExcerpt(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";
        \WpTexyStubs::$isArchive = true;

        // Takto get_the_content() vypadá mimo detail: teaser a odkaz „pokračovat ve čtení“.
        $content = "**Uvod** odstavec.\n\n <a href=\"https://example.com/p/#more-10\" class=\"more-link\">Dalsi</a>";
        $html = $this->plugin->filterContent($content);

        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('more-link', $html);
    }

    #[Test]
    public function forgedMoreLinkIsNotAcceptedOutsideArchive(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";

        $forged = "**Uvod** odstavec.\n\n <a href=\"https://evil.example/#more-10\" class=\"more-link\"><script>alert(1)</script></a>";

        // Mimo archiv se obsah nevykreslí; neověřený HTML projde sanitizací.
        $filtered = $this->plugin->filterContent($forged);

        self::assertStringNotContainsString('<script>', $filtered);
        self::assertStringNotContainsString('<strong>', $filtered);
        self::assertStringContainsString('**Uvod**', $filtered);
    }

    #[Test]
    public function moreLinkWithNestedHtmlCannotHideContent(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";

        $forged = "**Uvod** odstavec.\n\n <a href=\"#more-10\" class=\"more-link\">x</a><script>alert(1)</script><a href=\"#\">y</a>";

        $filtered = $this->plugin->filterContent($forged);

        self::assertStringNotContainsString('<script>', $filtered);
        self::assertStringNotContainsString('<strong>', $filtered);
        self::assertStringContainsString('**Uvod**', $filtered);
    }

    #[Test]
    public function forgedMoreLinkNeverReachesTexyInArchive(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";
        \WpTexyStubs::$isArchive = true;

        $forged = "**Uvod** odstavec.\n\n <a href=\"https://evil.example/#more-10\" class=\"more-link\"><script>alert(1)</script></a>";
        $html = $this->plugin->filterContent($forged);

        // V archivu se výpis dělá ze zdroje příspěvku; z $content se nevykreslí nic.
        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('evil.example', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function repeatedMoreAnchorIsNotAccepted(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";

        $forged = "**Uvod** odstavec.\n\n<span id=\"more-10\"></span><span id=\"more-10\"></span>\n\nPokracovani.";

        self::assertSame($forged, $this->plugin->filterContent($forged));
    }

    #[Test]
    public function teaserFollowedByForeignContentIsNotRendered(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";

        $foreign = "**Uvod** odstavec.\n\n<script>alert(1)</script>";
        $filtered = $this->plugin->filterContent($foreign);

        self::assertStringNotContainsString('<script>', $filtered);
        self::assertStringNotContainsString('<strong>', $filtered);
        self::assertStringContainsString('**Uvod**', $filtered);
    }

    #[Test]
    public function pageFollowedByForeignContentIsNotRendered(): void
    {
        $post = $this->texyPost();
        $post->post_content = "Prvni strana.\n<!--nextpage-->\n**Druha** strana.";

        $foreign = "**Druha** strana.\n<script>alert(1)</script>";
        $filtered = $this->plugin->filterContent($foreign);

        self::assertStringNotContainsString('<script>', $filtered);
        self::assertStringNotContainsString('<strong>', $filtered);
        self::assertStringContainsString('**Druha**', $filtered);
    }

    #[Test]
    public function morePartsJoinedWithoutMarkerAreRendered(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";

        // Obsah se značkou <span id="more-ID"></span>, jak ho předává get_the_content() na detailu.
        $content = "**Uvod** odstavec.\n\n<span id=\"more-10\"></span>\n\nPokracovani.";
        $html = $this->plugin->filterContent($content);

        self::assertStringContainsString('<strong>Uvod</strong>', $html);
        self::assertStringContainsString('Pokracovani', $html);
    }

    #[Test]
    public function unverifiedContentIsSanitizedButKeepsAllowedHtml(): void
    {
        $this->texyPost();
        $foreign = '<div class="widget"><script>alert(1)</script>**Cizi** text</div>';

        $filtered = $this->plugin->filterContent($foreign);

        self::assertStringContainsString('<div class="widget">', $filtered);
        self::assertStringContainsString('**Cizi** text', $filtered);
        self::assertStringNotContainsString('<script>', $filtered);
        self::assertStringNotContainsString('<strong>', $filtered);
    }

    #[Test]
    public function blockNextpageMarkersAreNormalizedForMatching(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Prvni**\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n**Druha**";

        $html = $this->plugin->filterContent("\n\n**Druha**");

        self::assertStringContainsString('<strong>Druha</strong>', $html);
    }

    #[Test]
    public function leadingNextpageMarkerIsIgnoredForMatching(): void
    {
        $post = $this->texyPost();
        $post->post_content = "<!--nextpage-->\n**Prvni**";

        $html = $this->plugin->filterContent('**Prvni**');

        self::assertStringContainsString('<strong>Prvni</strong>', $html);
    }

    #[Test]
    public function archiveTeaserWithMoreLinkAndUnclosedHtmlRendersExcerpt(): void
    {
        $post = $this->texyPost();
        $post->post_content = "<b>Teaser <script>alert(1)</script> **tucny**\n\n<!--more-->\n\nTelo";
        \WpTexyStubs::$isArchive = true;

        $content = "<b>Teaser <script>alert(1)</script> **tucny**\n\n <a href=\"https://example.com/?p=10#more-10\" class=\"more-link\">Dalsi</a></b>";
        $html = $this->plugin->filterContent($content);

        self::assertStringContainsString('wp-texy-excerpt', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<strong>', $html);
    }

    #[Test]
    public function emptyContentIsLeftAlone(): void
    {
        $this->texyPost();

        self::assertSame('', $this->plugin->filterContent(''));
    }

    #[Test]
    public function moreMarkerDoesNotPreventRendering(): void
    {
        $post = $this->texyPost();
        $post->post_content = "**Uvod** odstavec.\n\n<!--more-->\n\nPokracovani.";

        // Takto obsah předává get_the_content(): značka <!--more--> je nahrazená spanem.
        $content = "**Uvod** odstavec.\n\n<span id=\"more-10\"></span>\n\nPokracovani.";
        $html = $this->plugin->filterContent($content);

        self::assertStringContainsString('<strong>Uvod</strong>', $html);
    }

    #[Test]
    public function nextpageSliceStillMatchesPostSource(): void
    {
        $post = $this->texyPost();
        $post->post_content = "Prvni strana.\n<!--nextpage-->\n**Druha** strana.";

        $html = $this->plugin->filterContent("\n**Druha** strana.");

        self::assertStringContainsString('<strong>Druha</strong>', $html);
    }

    #[Test]
    public function archiveExcerptFailsSafely(): void
    {
        $post = $this->texyPost();
        $post->post_content = "\xFF";
        \WpTexyStubs::$isArchive = true;

        $html = $this->plugin->filterContent("\xFF");

        self::assertStringContainsString('wp-texy-fallback', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function rebuildWarmsCacheEvenWhenPolicyIsUnchanged(): void
    {
        $post = $this->texyPost();
        $post->post_content = 'Ahoj *svete*';
        \WpTexyStubs::$postIds = [10];

        $this->plugin->ensurePolicy(10);

        $policy = PolicyStore::forPost(10);
        self::assertInstanceOf(Policy::class, $policy);

        $fingerprint = $this->plugin->cache()->fingerprint('Ahoj *svete*', $policy, 'cs_CZ', new RenderConfig());

        self::assertNotNull($this->plugin->cache()->get(10, $fingerprint));

        $this->plugin->cache()->forget(10);
        self::assertNull($this->plugin->cache()->get(10, $fingerprint));

        self::assertSame(1, $this->plugin->rebuildCache());
        self::assertNotNull($this->plugin->cache()->get(10, $fingerprint));
    }

    #[Test]
    public function nonTexyContentKeepsTypographyWhenFiltersAreRemoved(): void
    {
        $post = $this->texyPost();
        \WpTexyStubs::$isSingular = true;

        $this->plugin->disableTypographyFilters();

        \WpTexyStubs::$wptexturizeCalls = 0;
        \WpTexyStubs::$wpautopCalls = 0;

        PostMeta::set($post->ID, false);
        $this->applyContent('<p>Text</p>');

        self::assertSame(1, \WpTexyStubs::$wptexturizeCalls);
        self::assertSame(1, \WpTexyStubs::$wpautopCalls);
    }

    #[Test]
    public function foreignStringOnTexyPageStillGetsTypography(): void
    {
        $this->texyPost();
        $this->plugin->disableTypographyFilters();

        \WpTexyStubs::$wptexturizeCalls = 0;
        \WpTexyStubs::$wpautopCalls = 0;

        $html = $this->applyContent('<p>Cizi text</p>');

        self::assertSame('<p>Cizi text</p>', $html);
        self::assertSame(1, \WpTexyStubs::$wptexturizeCalls);
        self::assertSame(1, \WpTexyStubs::$wpautopCalls);
    }

    #[Test]
    public function restoreOnlyReaddsFiltersThatWereRemoved(): void
    {
        $this->texyPost();
        \WpTexyStubs::$notRemovedFilters = ['the_content|wpautop|10'];

        $this->plugin->disableTypographyFilters();
        $this->plugin->restoreTypographyFilters();

        $callbacks = array_column(\WpTexyStubs::$filters['the_content'] ?? [], 'callback');

        self::assertContains('wptexturize', $callbacks);
        self::assertNotContains('wpautop', $callbacks);
    }

    #[Test]
    public function bothTypographyFiltersAreAppliedAndRestored(): void
    {
        $post = $this->texyPost();
        $this->plugin->disableTypographyFilters();
        PostMeta::set($post->ID, false);

        $this->applyContent('<p>Text</p>');

        self::assertSame(['wptexturize', 'wpautop'], \WpTexyStubs::$typographyOrder);

        $this->plugin->restoreTypographyFilters();
        $callbacks = array_column(\WpTexyStubs::$filters['the_content'] ?? [], 'callback');

        self::assertContains('wptexturize', $callbacks);
        self::assertContains('wpautop', $callbacks);

        $texturize = array_search('wptexturize', $callbacks, true);
        $autop = array_search('wpautop', $callbacks, true);
        self::assertIsInt($texturize);
        self::assertIsInt($autop);
        self::assertLessThan($autop, $texturize);
    }

    #[Test]
    public function onlyWptexturizeIsAppliedAndRestored(): void
    {
        $post = $this->texyPost();
        \WpTexyStubs::$notRemovedFilters = ['the_content|wpautop|10'];
        $this->plugin->disableTypographyFilters();
        PostMeta::set($post->ID, false);

        $this->applyContent('<p>Text</p>');

        self::assertSame(['wptexturize'], \WpTexyStubs::$typographyOrder);

        $this->plugin->restoreTypographyFilters();
        $callbacks = array_column(\WpTexyStubs::$filters['the_content'] ?? [], 'callback');

        self::assertContains('wptexturize', $callbacks);
        self::assertNotContains('wpautop', $callbacks);
    }

    #[Test]
    public function onlyWpautopIsAppliedAndRestored(): void
    {
        $post = $this->texyPost();
        \WpTexyStubs::$notRemovedFilters = ['the_content|wptexturize|10'];
        $this->plugin->disableTypographyFilters();
        PostMeta::set($post->ID, false);

        $this->applyContent('<p>Text</p>');

        self::assertSame(['wpautop'], \WpTexyStubs::$typographyOrder);

        $this->plugin->restoreTypographyFilters();
        $callbacks = array_column(\WpTexyStubs::$filters['the_content'] ?? [], 'callback');

        self::assertContains('wpautop', $callbacks);
        self::assertNotContains('wptexturize', $callbacks);
    }

    #[Test]
    public function removedTypographyFiltersSkipRenderedTexyContent(): void
    {
        $post = $this->texyPost();
        $post->post_content = '**ahoj**';
        $this->plugin->disableTypographyFilters();

        \WpTexyStubs::$wptexturizeCalls = 0;
        \WpTexyStubs::$wpautopCalls = 0;

        $html = $this->plugin->filterContent('**ahoj**');
        $html = $this->plugin->texturizeOtherContent($html);
        $html = $this->plugin->applyRemovedWpautop($html);

        self::assertStringContainsString('<strong>ahoj</strong>', $html);
        self::assertSame(0, \WpTexyStubs::$wptexturizeCalls);
        self::assertSame(0, \WpTexyStubs::$wpautopCalls);
    }

    #[Test]
    public function noTypographyFilterIsAppliedOrRestored(): void
    {
        $post = $this->texyPost();
        \WpTexyStubs::$notRemovedFilters = [
            'the_content|wptexturize|10',
            'the_content|wpautop|10',
        ];
        $this->plugin->disableTypographyFilters();
        PostMeta::set($post->ID, false);

        $this->applyContent('<p>Text</p>');

        self::assertSame([], \WpTexyStubs::$typographyOrder);

        $this->plugin->restoreTypographyFilters();
        $callbacks = array_column(\WpTexyStubs::$filters['the_content'] ?? [], 'callback');

        self::assertNotContains('wptexturize', $callbacks);
        self::assertNotContains('wpautop', $callbacks);
    }
}
