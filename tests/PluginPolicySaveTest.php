<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Plugin;
use WpTexy\PolicyStore;
use WpTexy\PostMeta;
use WpTexy\Profiles;

/**
 * Snapshot politiky se řídí užším z práv autora a toho, kdo obsah ukládá,
 * a bez změny obsahu se nikdy sám nerozšíří.
 */
final class PluginPolicySaveTest extends TestCase
{
    private const TRUSTED_ID = 1;

    private const EDITOR_ID = 2;

    private Plugin $plugin;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            self::TRUSTED_ID => ['unfiltered_html', 'edit_posts', 'edit_others_posts'],
            // Multisite editor: smí upravovat cizí příspěvky, ale nemá unfiltered_html.
            self::EDITOR_ID => ['edit_posts', 'edit_others_posts'],
        ];
        \WpTexyStubs::$kses = [
            'post' => ['p' => true, 'b' => true],
        ];
        $this->plugin = Plugin::instance();
    }

    protected function tearDown(): void
    {
        \WpTexyStubs::reset();
    }

    private function texyPost(string $content, int $authorId = self::TRUSTED_ID): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = 10;
        $post->post_author = $authorId;
        $post->post_content = $content;
        \WpTexyStubs::$post = $post;

        PostMeta::set(10, true);

        return $post;
    }

    private function snapshotId(): ?string
    {
        return PolicyStore::forPost(10)?->id;
    }

    #[Test]
    public function editorSavingScriptIntoTrustedPostNarrowsSnapshot(): void
    {
        $post = $this->texyPost('Puvodni text.');

        \WpTexyStubs::$currentUserId = self::TRUSTED_ID;
        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::TRUSTED, $this->snapshotId());

        $post->post_content = '<script>alert(1)</script>';
        \WpTexyStubs::$currentUserId = self::EDITOR_ID;
        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::AUTHOR, $this->snapshotId());
        self::assertSame(Profiles::AUTHOR, \wp_texy_policy(['post_id' => 10])->id);

        $html = \wp_texy_render($post->post_content, ['post_id' => 10]);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function legacyTrustedSnapshotWithoutHashNarrowsOnEditorSave(): void
    {
        $post = $this->texyPost('<script>alert(1)</script>');
        PolicyStore::store(10, Profiles::forUser(self::TRUSTED_ID));

        \WpTexyStubs::$currentUserId = self::EDITOR_ID;
        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::AUTHOR, $this->snapshotId());

        $html = \wp_texy_render($post->post_content, ['post_id' => 10]);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function editorSaveWithoutContentChangeKeepsTrustedSnapshot(): void
    {
        $this->texyPost('<script>alert(1)</script>');

        \WpTexyStubs::$currentUserId = self::TRUSTED_ID;
        $this->plugin->ensurePolicyOnSave(10);

        // Úprava metadat (např. titulku) obsah nemění, snapshot zůstává.
        \WpTexyStubs::$currentUserId = self::EDITOR_ID;
        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::TRUSTED, $this->snapshotId());
    }

    #[Test]
    public function rebuildDoesNotWidenNarrowerSnapshot(): void
    {
        $post = $this->texyPost('Text.');
        PolicyStore::store(10, Profiles::forUser(0));
        PolicyStore::storeHash(10, PolicyStore::contentHash($post->post_content, $post->post_excerpt));
        \WpTexyStubs::$postIds = [10];
        \WpTexyStubs::$currentUserId = self::TRUSTED_ID;

        self::assertSame(1, $this->plugin->rebuildCache());

        self::assertSame(Profiles::GUEST, $this->snapshotId());
        self::assertSame(Profiles::GUEST, \wp_texy_policy(['post_id' => 10])->id);
    }

    #[Test]
    public function promotedAuthorDoesNotReviveScriptWithoutContentChange(): void
    {
        $post = $this->texyPost('<script>alert(1)</script>', self::EDITOR_ID);

        \WpTexyStubs::$currentUserId = self::EDITOR_ID;
        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::AUTHOR, $this->snapshotId());

        // Povýšení autora samo o sobě snapshot nerozšíří: ani rebuild,
        // ani uložení beze změny obsahu.
        \WpTexyStubs::$caps[self::EDITOR_ID][] = 'unfiltered_html';
        \WpTexyStubs::$postIds = [10];
        $this->plugin->rebuildCache();
        self::assertSame(Profiles::AUTHOR, $this->snapshotId());

        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::AUTHOR, $this->snapshotId());

        $html = \wp_texy_render($post->post_content, ['post_id' => 10]);
        self::assertStringNotContainsString('<script>', $html);

        // Teprve vědomá změna obsahu autorem samým snapshot přepočítá.
        $post->post_content = '<script>alert(1)</script> upraveno';
        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::TRUSTED, $this->snapshotId());
    }

    #[Test]
    public function programmaticSaveWithoutUserDoesNotWidenSnapshot(): void
    {
        $post = $this->texyPost('Text.');
        PolicyStore::store(10, Profiles::forUser(0));
        PolicyStore::storeHash(10, PolicyStore::contentHash($post->post_content, $post->post_excerpt));

        $post->post_content = '<script>alert(1)</script>';
        \WpTexyStubs::$currentUserId = 0;
        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::GUEST, $this->snapshotId());
    }

    #[Test]
    public function programmaticSaveWithoutUserNarrowsTrustedSnapshotToGuest(): void
    {
        $post = $this->texyPost('Puvodni text.');

        \WpTexyStubs::$currentUserId = self::TRUSTED_ID;
        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::TRUSTED, $this->snapshotId());

        // Změna obsahu bez přihlášeného uživatele: ukládající je guest,
        // stejně jako to hlásí wp_texy_effective_policy(10, 0).
        $post->post_content = '<script>alert(1)</script>';
        \WpTexyStubs::$currentUserId = 0;

        self::assertSame(Profiles::GUEST, \wp_texy_effective_policy(10, 0)->id);
        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::GUEST, $this->snapshotId());
        $html = \wp_texy_render($post->post_content, ['post_id' => 10]);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function programmaticFirstSaveOfTrustedPostStoresGuestSnapshot(): void
    {
        $this->texyPost('<script>alert(1)</script>');

        \WpTexyStubs::$currentUserId = 0;
        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::GUEST, $this->snapshotId());
    }

    #[Test]
    public function legacyContentHashDoesNotLookLikeContentChange(): void
    {
        $post = $this->texyPost('<script>alert(1)</script>');
        PolicyStore::store(10, Profiles::forUser(self::TRUSTED_ID));
        // Hash ve starém formátu (spojení přes \0) před opravou nejednoznačnosti.
        PolicyStore::storeHash(10, hash('sha256', $post->post_content . "\0" . $post->post_excerpt));

        // Cron publikování bez uživatele nesmí kvůli změně formátu hashe
        // zúžit snapshot na guest; hash se přepíše do nového formátu.
        \WpTexyStubs::$currentUserId = 0;
        $this->plugin->ensurePolicyOnSave(10);

        self::assertSame(Profiles::TRUSTED, $this->snapshotId());
        self::assertSame(
            PolicyStore::contentHash($post->post_content, $post->post_excerpt),
            PolicyStore::hashForPost(10),
        );
    }

    #[Test]
    public function autosaveAndRevisionDoNotTouchSnapshot(): void
    {
        $this->texyPost('Text.');
        PolicyStore::store(10, Profiles::forUser(0));
        \WpTexyStubs::$currentUserId = self::TRUSTED_ID;

        \WpTexyStubs::$isAutosave = true;
        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::GUEST, $this->snapshotId());
        self::assertNull(PolicyStore::hashForPost(10));

        \WpTexyStubs::$isAutosave = false;
        \WpTexyStubs::$isRevision = true;
        $this->plugin->ensurePolicyOnSave(10);
        self::assertSame(Profiles::GUEST, $this->snapshotId());
        self::assertNull(PolicyStore::hashForPost(10));
    }
}
