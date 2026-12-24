<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Policy;
use WpTexy\PolicyStore;
use WpTexy\Plugin;
use WpTexy\PostMeta;
use WpTexy\Profiles;
use WpTexy\Settings;

/**
 * Veřejné API: politika, snapshot příspěvku, konfigurace a filtry.
 */
final class ApiTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['edit_posts'],
            2 => ['unfiltered_html', 'edit_posts'],
        ];
        \WpTexyStubs::$kses = [
            'post' => ['p' => true],
        ];
    }

    private function post(int $id = 10, int $authorId = 1, bool $isTexy = true): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_author = $authorId;
        \WpTexyStubs::$post = $post;

        PostMeta::set($id, $isTexy);

        return $post;
    }

    #[Test]
    public function policyUsesStoredSnapshotForPost(): void
    {
        $this->post(10, 2);
        PolicyStore::store(10, new Policy('guest', ['phrase/strong' => true], false));

        $policy = \wp_texy_policy(['post_id' => 10, 'author_id' => 2]);

        self::assertSame('guest', $policy->id);
    }

    #[Test]
    public function policyDerivesAuthorFromPost(): void
    {
        $this->post(10, 1);

        $policy = \wp_texy_policy(['post_id' => 10]);

        self::assertSame(Profiles::AUTHOR, $policy->id);
    }

    #[Test]
    public function authorIdCannotOverridePostAuthor(): void
    {
        $this->post(10, 1);

        $policy = \wp_texy_policy(['post_id' => 10, 'author_id' => 2]);

        self::assertSame(Profiles::AUTHOR, $policy->id);
    }

    #[Test]
    public function authorIdIsIgnoredForGuestPost(): void
    {
        $this->post(10, 0);

        $policy = \wp_texy_policy(['post_id' => 10, 'author_id' => 2]);

        self::assertSame(Profiles::GUEST, $policy->id);
    }

    #[Test]
    public function missingPostNeverUsesSuppliedAuthor(): void
    {
        \WpTexyStubs::$post = null;

        $policy = \wp_texy_policy(['post_id' => 999, 'author_id' => 2]);

        self::assertSame(Profiles::GUEST, $policy->id);
    }

    #[Test]
    public function invalidPostIdNeverFallsBackToAuthor(): void
    {
        // String z requestu, nula i záporné ID: volající myslel příspěvek,
        // takže bez ověřitelné identity platí guest, ne author_id.
        foreach (['10', 0, -1, null, true] as $postId) {
            $policy = \wp_texy_policy(['post_id' => $postId, 'author_id' => 2]);

            self::assertSame(Profiles::GUEST, $policy->id);
        }
    }

    #[Test]
    public function authorIdIsUsedWithoutPostId(): void
    {
        $policy = \wp_texy_policy(['author_id' => 2]);

        self::assertSame(Profiles::TRUSTED, $policy->id);
    }

    #[Test]
    public function configContainsGenericEditorData(): void
    {
        $this->post(10, 1);
        \WpTexyStubs::$options[Settings::OPTION] = ['heading_top' => 4];

        $config = \wp_texy_config(['post_id' => 10, 'locale' => 'cs_CZ']);

        self::assertSame(1, $config['api_version']);
        self::assertSame(Profiles::AUTHOR, $config['profile_id']);
        self::assertSame(4, $config['render_config']['heading_top']);
        self::assertSame('cs_CZ', $config['locale']);
        self::assertTrue($config['is_texy']);
        self::assertIsArray($config['allowed_syntax']);
        self::assertSame(['post', 'page'], $config['post_types']);
        // Komentáře jsou opt-in: bez vědomého zapnutí majitelem false,
        // aby editor v komentářích nenabízel, co se nerenderuje.
        self::assertFalse($config['comments']);
        self::assertTrue($config['terms']);
        self::assertSame(Settings::DEFAULTS['excerpt_words'], $config['excerpt_words']);
        // Limit musí sedět s konstantou renderu, ne s duplicitním číslem.
        self::assertSame(Plugin::MAX_GUEST_SOURCE_LENGTH, $config['guest_source_limit']);
    }

    #[Test]
    public function configReportsEnabledCommentsAndSettings(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = [
            'comments' => true,
            'terms' => false,
            'excerpt_words' => 30,
        ];

        $config = \wp_texy_config(['author_id' => 0]);

        self::assertTrue($config['comments']);
        self::assertFalse($config['terms']);
        self::assertSame(30, $config['excerpt_words']);
        self::assertSame(Plugin::MAX_GUEST_SOURCE_LENGTH, $config['guest_source_limit']);
    }

    #[Test]
    public function configUsesEffectivePostTypes(): void
    {
        add_filter('wp_texy_post_types', static function (array $types): array {
            $types[] = 'product';

            return $types;
        });

        $plugin = Plugin::instance();

        self::assertContains('product', $plugin->texyPostTypes());

        $config = \wp_texy_config(['author_id' => 1]);

        self::assertContains('product', $config['post_types']);
    }

    #[Test]
    public function policyFilterCanOnlyNarrow(): void
    {
        add_filter('wp_texy_policy', static function (Policy $policy): Policy {
            return new Policy(
                $policy->id,
                ['phrase/strong' => true],
                allowedTags: false,
                version: $policy->version,
            );
        });

        $policy = \wp_texy_policy(['author_id' => 1]);

        self::assertTrue($policy->syntaxEnabled('phrase/strong'));
        self::assertFalse($policy->syntaxEnabled('table'));
    }

    #[Test]
    public function policyFilterCanNarrowUrlSchemes(): void
    {
        // Trusted autor má navíc ftp; filtr ho odebere a zúžení musí projít
        // validací podmnožiny, ne být odmítnuto jako rozšíření.
        add_filter('wp_texy_policy', static function (Policy $policy): Policy {
            return new Policy(
                $policy->id,
                $policy->allowedSyntax,
                $policy->allowedTags,
                $policy->allowedClasses,
                $policy->allowedStyles,
                linkSchemes: Policy::LINK_SCHEMES,
                imageSchemes: $policy->imageSchemes,
                version: $policy->version,
                linkNoFollow: $policy->linkNoFollow,
            );
        });

        $policy = \wp_texy_policy(['author_id' => 2]);

        self::assertSame(Profiles::TRUSTED, $policy->id);
        self::assertSame(Policy::LINK_SCHEMES, $policy->linkSchemes);
    }

    #[Test]
    public function policyFilterCannotBroaden(): void
    {
        add_filter('wp_texy_policy', static function (): Policy {
            return new Policy('guest', ['*' => true], allowedTags: true);
        });

        $policy = \wp_texy_policy(['author_id' => 1]);

        self::assertSame(Profiles::AUTHOR, $policy->id);
        self::assertFalse($policy->syntaxEnabled('*'));
    }

    #[Test]
    public function policyFilterCannotGrantCustomSyntaxThroughWildcard(): void
    {
        add_filter('wp_texy_policy', static function (Policy $policy): Policy {
            $syntax = $policy->allowedSyntax;
            $syntax['test/custom'] = true;

            return new Policy(
                id: $policy->id,
                allowedSyntax: $syntax,
                allowedTags: $policy->allowedTags,
                allowedClasses: $policy->allowedClasses,
                allowedStyles: $policy->allowedStyles,
                linkSchemes: $policy->linkSchemes,
                imageSchemes: $policy->imageSchemes,
                version: $policy->version,
            );
        });

        $policy = \wp_texy_policy(['author_id' => 2]);

        self::assertSame(Profiles::TRUSTED, $policy->id);
        self::assertFalse($policy->explicitlyEnabled('test/custom'));
    }

    #[Test]
    public function effectivePolicyAppliesSaverIdFilter(): void
    {
        // Trusted autor i trusted ukládající: bez filtru by prošla tabulka.
        $this->post(10, 2);

        // Filtr zužuje jen podle saver_id; při skládání průniku ze dvou
        // wp_texy_policy() volání by saver_id v kontextu chybělo a zúžení
        // by se v náhledu neuplatnilo, ačkoli při uložení ano.
        add_filter('wp_texy_policy', static function (Policy $policy, array $context): Policy {
            if (($context['saver_id'] ?? null) !== 2) {
                return $policy;
            }

            return new Policy(
                $policy->id,
                ['phrase/strong' => true],
                allowedTags: false,
                linkSchemes: $policy->linkSchemes,
                imageSchemes: $policy->imageSchemes,
                version: $policy->version,
                linkNoFollow: $policy->linkNoFollow,
            );
        }, 10, 2);

        $policy = \wp_texy_effective_policy(10, 2);

        self::assertTrue($policy->syntaxEnabled('phrase/strong'));
        self::assertFalse($policy->syntaxEnabled('table'));
    }

    #[Test]
    public function effectivePolicyIntersectsSnapshotAndSaver(): void
    {
        // Trusted příspěvek se snapshotem zúženým na guest; author
        // ukládající ho nesmí rozšířit zpět.
        $this->post(10, 2);
        PolicyStore::store(10, new Policy('guest', ['phrase/strong' => true], false));

        $policy = \wp_texy_effective_policy(10, 1);

        self::assertSame('guest', $policy->id);
        self::assertTrue($policy->syntaxEnabled('phrase/strong'));
        self::assertFalse($policy->syntaxEnabled('table'));
    }

    #[Test]
    public function effectivePolicyNarrowsTrustedPostBySaver(): void
    {
        $this->post(10, 2);

        $policy = \wp_texy_effective_policy(10, 1);

        self::assertSame(Profiles::AUTHOR, $policy->id);
    }

    #[Test]
    public function effectivePolicyFailsClosedWhenFilterThrows(): void
    {
        $this->post(10, 2);

        add_filter('wp_texy_policy', static function (Policy $policy, array $context): Policy {
            if (isset($context['saver_id'])) {
                throw new \RuntimeException('boom');
            }

            return $policy;
        }, 10, 2);

        $policy = \wp_texy_effective_policy(10, 2);

        self::assertSame(Profiles::GUEST, $policy->id);
        self::assertSame([], $policy->allowedSyntax);
        self::assertFalse($policy->allowedTags);
    }

    #[Test]
    public function effectivePolicyFailsClosedForInvalidIds(): void
    {
        $this->post(10, 2);

        foreach ([[0, 2], [-1, 2], [10, -1], [999, 2]] as [$postId, $saverId]) {
            $policy = \wp_texy_effective_policy($postId, $saverId);

            self::assertSame(Profiles::GUEST, $policy->id);
            self::assertSame([], $policy->allowedSyntax);
            self::assertFalse($policy->allowedTags);
        }
    }

    #[Test]
    public function effectivePolicyTreatsSaverZeroAsGuest(): void
    {
        // Programové uložení bez uživatele: stejně jako při uložení platí
        // guest profil ukládajícího.
        $this->post(10, 2);

        $policy = \wp_texy_effective_policy(10, 0);

        self::assertSame(Profiles::GUEST, $policy->id);
        self::assertTrue($policy->syntaxEnabled('phrase/strong'));
    }

    #[Test]
    public function grantsFilterCanExtendProfileSyntax(): void
    {
        add_filter('wp_texy_grants', static function (array $grants): array {
            $grants[Profiles::GUEST]['table'] = true;

            return $grants;
        });

        $policy = Profiles::forUser(0);

        self::assertTrue($policy->syntaxEnabled('table'));
    }

    #[Test]
    public function renderUsesSnapshotForPost(): void
    {
        $this->post(10, 2);
        PolicyStore::store(10, new Policy('guest', ['phrase/strong' => true], false));

        $source = "| A | B\n|---|---\n| 1 | 2";
        $html = \wp_texy_render($source, ['post_id' => 10, 'author_id' => 2]);

        self::assertStringNotContainsString('<table', $html);
    }

    #[Test]
    public function cacheIsUsableWithoutCustomSyntaxes(): void
    {
        self::assertTrue(\_wp_texy_syntax_cache_usable());
    }

    #[Test]
    public function cacheIsDisabledWithoutSyntaxFingerprint(): void
    {
        add_filter('wp_texy_syntaxes', static fn (array $registrars): array => [
            ...$registrars,
            static function (): void {
            },
        ]);

        self::assertFalse(\_wp_texy_syntax_cache_usable());
    }

    #[Test]
    public function cacheIsEnabledWithSyntaxFingerprint(): void
    {
        add_filter('wp_texy_syntaxes', static fn (array $registrars): array => [
            ...$registrars,
            static function (): void {
            },
        ]);
        add_filter('wp_texy_syntaxes_fingerprint', static fn (): string => 'v1');

        self::assertTrue(\_wp_texy_syntax_cache_usable());
    }

    #[Test]
    public function invalidSyntaxFingerprintDisablesCache(): void
    {
        add_filter('wp_texy_syntaxes', static fn (array $registrars): array => [
            ...$registrars,
            static function (): void {
            },
        ]);
        add_filter('wp_texy_syntaxes_fingerprint', static fn (): array => []);

        self::assertFalse(\_wp_texy_syntax_cache_usable());
    }

    #[Test]
    public function sourceApiReturnsFilteredSourceAndFailsClosed(): void
    {
        $post = $this->post(10, 1);
        $post->post_content = '<p>fallback</p>';
        $post->post_content_filtered = 'Zdroj **b**';

        self::assertSame('Zdroj **b**', \wp_texy_source(10));
        self::assertNull(\wp_texy_source(0));
        self::assertNull(\wp_texy_source(-1));

        // Legacy příspěvek: zdroj ještě v post_content.
        $post->post_content_filtered = '';
        $post->post_content = 'Stary zdroj';
        self::assertSame('Stary zdroj', \wp_texy_source(10));

        // Ne-Texy příspěvek zdroj nemá, fallback se nevrací.
        PostMeta::set(10, false);
        self::assertNull(\wp_texy_source(10));
    }
}
