<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Texy\Syntax;
use WpTexy\Policy;
use WpTexy\PolicyStore;
use WpTexy\Profiles;

/**
 * Uložený snapshot nesmí rozšířit práva; nofollow; HTML komentáře u autora.
 */
final class SecurityHardeningTest extends TestCase
{
    private const AUTHOR_ID = 1;

    private const TRUSTED_ID = 2;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            self::AUTHOR_ID => ['edit_posts'],
            self::TRUSTED_ID => ['unfiltered_html', 'edit_posts'],
        ];
        \WpTexyStubs::$kses = [
            'post' => ['p' => true, 'b' => true],
        ];
    }

    private function post(int $id, int $authorId): \WP_Post
    {
        $post = new \WP_Post();
        $post->ID = $id;
        $post->post_author = $authorId;
        \WpTexyStubs::$post = $post;

        return $post;
    }

    #[Test]
    public function demotedAuthorDoesNotKeepTrustedSnapshot(): void
    {
        // Příspěvek byl uložen, když měl autor práva důvěryhodného, ale už je nemá.
        $this->post(10, self::AUTHOR_ID);
        PolicyStore::store(10, Profiles::forUser(self::TRUSTED_ID));

        $policy = \wp_texy_policy(['post_id' => 10]);

        self::assertSame(Profiles::AUTHOR, $policy->id);
        self::assertFalse($policy->syntaxEnabled(Syntax::HtmlComment));
        self::assertSame(false, $policy->allowedClasses);
        self::assertTrue($policy->linkNoFollow);

        $html = \wp_texy_render('<script>alert(1)</script>', ['post_id' => 10]);

        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function tamperedSnapshotCannotBroadenPolicy(): void
    {
        $this->post(10, self::AUTHOR_ID);
        PolicyStore::store(10, new Policy(
            'author',
            ['*' => true],
            true,
            true,
            true,
            '~.~A',
            '~.~A',
            linkNoFollow: false,
        ));

        $policy = \wp_texy_policy(['post_id' => 10]);

        self::assertSame(Profiles::AUTHOR, $policy->id);
        self::assertSame(Policy::LINK_SCHEMES, $policy->linkSchemes);
        self::assertSame(Policy::IMAGE_SCHEMES, $policy->imageSchemes);
        self::assertTrue($policy->linkNoFollow);
    }

    #[Test]
    public function snapshotKeepsUrlRulesOfCurrentPolicy(): void
    {
        $this->post(10, self::AUTHOR_ID);
        PolicyStore::store(10, new Policy('guest', ['phrase/strong' => true], false, linkSchemes: '~.~A'));

        $policy = \wp_texy_policy(['post_id' => 10]);

        self::assertSame('guest', $policy->id);
        self::assertSame(Policy::LINK_SCHEMES, $policy->linkSchemes);
    }

    #[Test]
    public function narrowerSnapshotIsKept(): void
    {
        $this->post(10, self::AUTHOR_ID);
        PolicyStore::store(10, Profiles::forUser(0));

        $policy = \wp_texy_policy(['post_id' => 10]);

        self::assertSame(Profiles::GUEST, $policy->id);
    }

    #[Test]
    public function snapshotIsIgnoredWhenPostDoesNotExist(): void
    {
        \WpTexyStubs::$post = null;
        PolicyStore::store(10, Profiles::forUser(self::TRUSTED_ID));

        $policy = \wp_texy_policy(['post_id' => 10, 'author_id' => self::TRUSTED_ID]);

        self::assertSame(Profiles::GUEST, $policy->id);
    }

    #[Test]
    public function authorProfileHasNoHtmlComments(): void
    {
        self::assertFalse(Profiles::forUser(self::AUTHOR_ID)->syntaxEnabled(Syntax::HtmlComment));
        self::assertTrue(Profiles::forUser(self::TRUSTED_ID)->syntaxEnabled(Syntax::HtmlComment));
    }

    #[Test]
    public function authorCannotSmuggleScriptThroughHtmlComment(): void
    {
        $html = \wp_texy_render(
            '<!-- a --!> <script>alert(1)</script> -->',
            ['author_id' => self::AUTHOR_ID],
        );

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<!--', $html);
    }

    #[Test]
    public function linksFromUntrustedProfilesAreNofollow(): void
    {
        $source = '"odkaz":https://example.com';

        self::assertStringContainsString('nofollow', \wp_texy_render($source, ['author_id' => 0]));
        self::assertStringContainsString('nofollow', \wp_texy_render($source, ['author_id' => self::AUTHOR_ID]));
    }

    #[Test]
    public function trustedLinksAreNotNofollow(): void
    {
        $html = \wp_texy_render('"odkaz":https://example.com', ['author_id' => self::TRUSTED_ID]);

        self::assertStringContainsString('href="https://example.com"', $html);
        self::assertStringNotContainsString('nofollow', $html);
    }

    #[Test]
    public function noFollowSurvivesSnapshotRoundTrip(): void
    {
        $policy = new Policy('trusted', ['*' => true], true, linkNoFollow: false);

        self::assertFalse(Policy::fromArray($policy->toArray())->linkNoFollow);
    }

    #[Test]
    public function missingNoFollowInSnapshotMeansEnabled(): void
    {
        $restored = Policy::fromArray([
            'id' => 'guest',
            'allowedSyntax' => ['phrase/strong' => true],
            'allowedTags' => false,
        ]);

        self::assertTrue($restored->linkNoFollow);
    }

    #[Test]
    public function policyWithoutNoFollowIsNotSubsetOfPolicyWithIt(): void
    {
        $strict = new Policy('p', ['phrase/strong' => true], false);
        $loose = new Policy('p', ['phrase/strong' => true], false, linkNoFollow: false);

        self::assertFalse($loose->isSubsetOf($strict));
        self::assertTrue($strict->isSubsetOf($loose));
    }

    #[Test]
    public function fingerprintChangesWithNoFollow(): void
    {
        $strict = new Policy('p', ['phrase/strong' => true], false);
        $loose = new Policy('p', ['phrase/strong' => true], false, linkNoFollow: false);

        self::assertNotSame($strict->fingerprint(), $loose->fingerprint());
    }

    #[Test]
    public function withLinkPolicyOfTakesSchemesAndNoFollow(): void
    {
        $snapshot = new Policy('guest', ['phrase/strong' => true], false);
        $current = new Policy('trusted', ['*' => true], true, linkSchemes: '~https?:~A', linkNoFollow: false);

        $merged = $snapshot->withLinkPolicyOf($current);

        self::assertSame('guest', $merged->id);
        self::assertSame(['phrase/strong' => true], $merged->allowedSyntax);
        self::assertSame('~https?:~A', $merged->linkSchemes);
        self::assertFalse($merged->linkNoFollow);
    }
}
