<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Texy\Nodes\TextNode;
use Texy\Texy;
use WpTexy\Policy;
use WpTexy\PolicyStore;

final class PolicyTest extends TestCase
{
    #[Test]
    public function applyToDisablesEverythingNotListed(): void
    {
        $policy = new Policy('test', ['phrase/strong' => true], allowedTags: false);
        $texy = new Texy();

        $policy->applyTo($texy);

        self::assertTrue($texy->allowedSyntax['phrase/strong']);
        self::assertFalse($texy->allowedSyntax['phrase/em']);
        self::assertFalse($texy->allowedSyntax['table']);
        self::assertFalse($texy->allowedSyntax['html/tag']);
        self::assertFalse($texy->allowedSyntax['script']);
        self::assertSame(false, $texy->htmlPolicy->allowedTags);
    }

    #[Test]
    public function applyToWithWildcardEnablesAllButExplicitlyDisabled(): void
    {
        $policy = new Policy('test', ['*' => true, 'script' => false], allowedTags: true);
        $texy = new Texy();

        $policy->applyTo($texy);

        self::assertTrue($texy->allowedSyntax['table']);
        self::assertTrue($texy->allowedSyntax['html/tag']);
        self::assertFalse($texy->allowedSyntax['script']);
    }

    #[Test]
    public function unknownSyntaxIsRejected(): void
    {
        $policy = new Policy('test', ['neexistuje/xyz' => true], allowedTags: false);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('neexistuje/xyz');

        $policy->applyTo(new Texy());
    }

    #[Test]
    public function unknownDisabledSyntaxIsSkipped(): void
    {
        // Snapshot z doby, kdy rozšíření přidávalo vlastní syntaxi a politika
        // ji zakazovala; po vypnutí rozšíření nesmí render padat.
        $policy = new Policy(
            'test',
            ['phrase/strong' => true, 'rozsireni/vlastni' => false],
            allowedTags: false,
        );
        $texy = new Texy();

        $policy->applyTo($texy);

        self::assertTrue($texy->allowedSyntax['phrase/strong']);
        self::assertArrayNotHasKey('rozsireni/vlastni', $texy->allowedSyntax);
    }

    #[Test]
    public function syntaxEnabledRespectsWildcard(): void
    {
        $wildcard = new Policy('test', ['*' => true, 'script' => false], allowedTags: false);
        $explicit = new Policy('test', ['table' => true], allowedTags: false);

        self::assertTrue($wildcard->syntaxEnabled('table'));
        self::assertFalse($wildcard->syntaxEnabled('script'));

        self::assertTrue($explicit->syntaxEnabled('table'));
        self::assertFalse($explicit->syntaxEnabled('script'));
        self::assertFalse($explicit->syntaxEnabled('phrase/strong'));
    }

    #[Test]
    public function narrowerPolicyIsSubsetOfBase(): void
    {
        $base = new Policy(
            'author',
            ['table' => true, 'phrase/strong' => true],
            allowedTags: ['p' => true, 'strong' => ['class']],
            allowedClasses: ['highlight'],
            allowedStyles: ['color'],
        );
        $narrow = new Policy(
            'author',
            ['phrase/strong' => true],
            allowedTags: ['p' => true],
            allowedClasses: [],
            allowedStyles: [],
        );

        self::assertTrue($narrow->isSubsetOf($base));
        self::assertFalse($base->isSubsetOf($narrow));
    }

    #[Test]
    public function broaderTagsAreNotSubset(): void
    {
        $base = new Policy('author', ['table' => true], ['p' => true]);
        $broad = new Policy('author', ['table' => true], ['p' => true, 'script' => true]);

        self::assertFalse($broad->isSubsetOf($base));
    }

    #[Test]
    public function narrowedUrlSchemesAreSubset(): void
    {
        // A filter dropping mailto really narrows the policy and must pass.
        $base = new Policy('author', ['table' => true], false);
        $candidate = new Policy('author', ['table' => true], false, linkSchemes: '~https?:~A');

        self::assertTrue($candidate->isSubsetOf($base));
        self::assertFalse($base->isSubsetOf($candidate));
    }

    #[Test]
    public function broadenedUrlSchemesAreNotSubset(): void
    {
        $base = new Policy('author', ['table' => true], false);
        $candidate = new Policy(
            'author',
            ['table' => true],
            false,
            linkSchemes: '~https?:|mailto:|ftp:~A',
        );

        self::assertFalse($candidate->isSubsetOf($base));
    }

    #[Test]
    public function foreignUrlSchemePatternIsNotSubset(): void
    {
        $base = new Policy('author', ['table' => true], false);
        $candidate = new Policy('author', ['table' => true], false, linkSchemes: '~.~A');

        self::assertFalse($candidate->isSubsetOf($base));
    }

    #[Test]
    public function wildcardCannotReenableExplicitlyDisabledSyntax(): void
    {
        $base = new Policy('trusted', ['*' => true, 'script' => false], true);
        $candidate = new Policy('trusted', ['*' => true], true);

        self::assertFalse($candidate->isSubsetOf($base));
    }

    #[Test]
    public function explicitlyEnabledBuiltinSyntaxIsSubsetOfWildcard(): void
    {
        $base = new Policy('trusted', ['*' => true, 'script' => false], true);
        $candidate = new Policy('trusted', ['*' => true, 'script' => false, 'table' => true], true);

        self::assertTrue($candidate->isSubsetOf($base));
    }

    #[Test]
    public function customSyntaxCannotRideOnWildcard(): void
    {
        $base = new Policy('trusted', ['*' => true, 'script' => false], true);
        $candidate = new Policy(
            'trusted',
            ['*' => true, 'script' => false, 'test/custom' => true],
            true,
        );

        self::assertFalse($candidate->isSubsetOf($base));

        $granted = new Policy(
            'trusted',
            ['*' => true, 'script' => false, 'test/custom' => true],
            true,
        );

        self::assertTrue($granted->isSubsetOf($candidate));
    }

    #[Test]
    public function customSyntaxDisabledInBaseDoesNotBlockWildcardCandidate(): void
    {
        $base = new Policy('trusted', ['*' => true, 'custom/example' => false], true);
        $candidate = new Policy('trusted', ['*' => true], true);

        self::assertTrue($candidate->isSubsetOf($base));
    }

    #[Test]
    public function wildcardDoesNotReportCustomSyntaxAsEnabled(): void
    {
        $policy = new Policy('trusted', ['*' => true], true);

        self::assertTrue($policy->syntaxEnabled('table'));
        self::assertFalse($policy->syntaxEnabled('custom/example'));
    }

    #[Test]
    public function applyToWildcardDoesNotEnableCustomSyntax(): void
    {
        $texy = new Texy();
        $texy->addInlineSyntax(
            'test/custom',
            '~@@(.+?)@@~',
            static fn (mixed $context, array $matches): TextNode => new TextNode((string) ($matches[1] ?? '')),
        );

        $policy = new Policy('trusted', ['*' => true, 'script' => false], true);
        $policy->applyTo($texy);

        self::assertTrue($texy->allowedSyntax['table']);
        self::assertFalse($texy->allowedSyntax['test/custom']);

        $granted = new Policy(
            'trusted',
            ['*' => true, 'script' => false, 'test/custom' => true],
            true,
        );
        $granted->applyTo($texy);

        self::assertTrue($texy->allowedSyntax['test/custom']);
    }

    #[Test]
    public function emptyTagsAreSubsetOfNoTags(): void
    {
        $base = new Policy('guest', ['phrase/strong' => true], false);
        $candidate = new Policy('guest', ['phrase/strong' => true], []);

        self::assertTrue($candidate->isSubsetOf($base));
    }

    #[Test]
    public function emptyClassesAndStylesAreSubsetOfFalse(): void
    {
        $base = new Policy('guest', ['phrase/strong' => true], false);
        $candidate = new Policy('guest', ['phrase/strong' => true], false, [], []);

        self::assertTrue($candidate->isSubsetOf($base));
    }

    #[Test]
    public function attributeListIsSubsetOfWildcardAttributes(): void
    {
        $base = new Policy('author', ['table' => true], ['p' => true]);
        $candidate = new Policy('author', ['table' => true], ['p' => ['class']]);

        self::assertTrue($candidate->isSubsetOf($base));
        self::assertFalse($base->isSubsetOf($candidate));
    }

    #[Test]
    public function intersectKeepsOnlyWhatBothAllow(): void
    {
        $author = new Policy(
            'author',
            ['table' => true, 'phrase/strong' => true],
            ['p' => ['title'], 'div' => ['title', 'lang']],
            allowedClasses: ['highlight'],
            allowedStyles: ['color'],
        );
        $trusted = new Policy(
            'trusted',
            ['*' => true, 'script' => false],
            true,
            true,
            true,
            linkNoFollow: false,
        );

        $result = $trusted->intersect($author);

        self::assertSame('author', $result->id);
        self::assertTrue($result->syntaxEnabled('table'));
        self::assertFalse($result->syntaxEnabled('image'));
        self::assertSame(['p' => ['title'], 'div' => ['title', 'lang']], $result->allowedTags);
        self::assertSame(['highlight'], $result->allowedClasses);
        self::assertTrue($result->linkNoFollow);
    }

    #[Test]
    public function intersectOfIncomparablePoliciesDoesNotBroaden(): void
    {
        $a = new Policy('author', ['table' => true], ['p' => true, 'script' => true]);
        $b = new Policy('author', ['phrase/strong' => true], ['p' => ['title']]);

        $result = $a->intersect($b);

        self::assertFalse($result->syntaxEnabled('table'));
        self::assertFalse($result->syntaxEnabled('phrase/strong'));
        self::assertSame(['p' => ['title']], $result->allowedTags);
        self::assertTrue($result->isSubsetOf($a));
        self::assertTrue($result->isSubsetOf($b));
    }

    #[Test]
    public function intersectKeepsWildcardOnlyWhenBothHaveIt(): void
    {
        $trusted = new Policy('trusted', ['*' => true, 'script' => false], true, linkNoFollow: false);
        $other = new Policy('trusted', ['*' => true, 'html/comment' => false], true, linkNoFollow: false);

        $result = $trusted->intersect($other);

        self::assertTrue($result->syntaxEnabled('table'));
        self::assertFalse($result->syntaxEnabled('script'));
        self::assertFalse($result->syntaxEnabled('html/comment'));
    }

    #[Test]
    public function intersectDropsTrustedOnlyFtpSchemeSymmetrically(): void
    {
        $trusted = new Policy(
            'trusted',
            ['*' => true],
            true,
            true,
            true,
            linkSchemes: '~https?:|mailto:|ftp:~A',
            linkNoFollow: false,
        );
        $author = new Policy('author', ['table' => true], ['p' => true]);

        // An author saving a trusted post must not keep ftp, either way round.
        self::assertSame(Policy::LINK_SCHEMES, $trusted->intersect($author)->linkSchemes);
        self::assertSame(Policy::LINK_SCHEMES, $author->intersect($trusted)->linkSchemes);
        self::assertSame(Policy::IMAGE_SCHEMES, $trusted->intersect($author)->imageSchemes);
    }

    #[Test]
    public function intersectKeepsSchemesBothAllow(): void
    {
        $trusted = new Policy(
            'trusted',
            ['*' => true],
            true,
            linkSchemes: '~https?:|mailto:|ftp:~A',
            linkNoFollow: false,
        );

        // The built-in patterns round-trip unchanged, fingerprints stay stable.
        self::assertSame('~https?:|mailto:|ftp:~A', $trusted->intersect($trusted)->linkSchemes);

        $author = new Policy('author', ['table' => true], false);
        self::assertSame(Policy::LINK_SCHEMES, $author->intersect($author)->linkSchemes);

        $httpsOnly = new Policy('author', ['table' => true], false, linkSchemes: '~https:~A');
        self::assertSame('~https:~A', $author->intersect($httpsOnly)->linkSchemes);
        self::assertSame('~https:~A', $httpsOnly->intersect($author)->linkSchemes);
    }

    #[Test]
    public function intersectWithForeignSchemePatternFailsClosed(): void
    {
        $author = new Policy('author', ['table' => true], false);
        $foreign = new Policy('author', ['table' => true], false, linkSchemes: '~.~A');

        // What a foreign pattern allows cannot be proven, so no scheme passes.
        self::assertSame('~(?!)~A', $author->intersect($foreign)->linkSchemes);
        self::assertSame('~(?!)~A', $foreign->intersect($author)->linkSchemes);
        self::assertSame('~(?!)~A', $foreign->intersect($foreign)->linkSchemes);
    }

    #[Test]
    public function intersectOfWildcardsKeepsBuiltinExplicitlyEnabledOnOneSide(): void
    {
        $explicit = new Policy('trusted', ['*' => true, 'table' => true], true, linkNoFollow: false);
        $plain = new Policy('trusted', ['*' => true], true, linkNoFollow: false);

        // Obě politiky table povolují (jedna explicitně, druhá wildcardem);
        // průnik ji nesmí zakázat, v žádném pořadí.
        self::assertTrue($explicit->intersect($plain)->syntaxEnabled('table'));
        self::assertTrue($plain->intersect($explicit)->syntaxEnabled('table'));

        $disabled = new Policy('trusted', ['*' => true, 'table' => false], true, linkNoFollow: false);
        self::assertFalse($explicit->intersect($disabled)->syntaxEnabled('table'));
        self::assertFalse($disabled->intersect($explicit)->syntaxEnabled('table'));

        // Vlastní syntaxe dál vyžaduje explicitní povolení obou stran.
        $custom = new Policy('trusted', ['*' => true, 'rozsireni/vlastni' => true], true, linkNoFollow: false);
        self::assertFalse($custom->intersect($plain)->explicitlyEnabled('rozsireni/vlastni'));
        self::assertFalse($plain->intersect($custom)->explicitlyEnabled('rozsireni/vlastni'));
        self::assertTrue($custom->intersect($custom)->explicitlyEnabled('rozsireni/vlastni'));
    }

    #[Test]
    public function fingerprintIsStableRegardlessOfKeyOrder(): void
    {
        $first = new Policy(
            'p',
            ['phrase/strong' => true, 'table' => true],
            ['p' => true, 'b' => ['class']],
        );
        $second = new Policy(
            'p',
            ['table' => true, 'phrase/strong' => true],
            ['b' => ['class'], 'p' => true],
        );

        self::assertSame($first->fingerprint(), $second->fingerprint());
    }

    #[Test]
    public function fingerprintChangesWithPolicy(): void
    {
        $first = new Policy('p', ['table' => true], false);
        $second = new Policy('p', ['table' => false], false);

        self::assertNotSame($first->fingerprint(), $second->fingerprint());
    }

    #[Test]
    public function fromArrayRestoresEquivalentPolicy(): void
    {
        $policy = new Policy(
            'author',
            ['phrase/strong' => true, 'table' => false],
            ['p' => true, 'strong' => ['class']],
        );

        $restored = Policy::fromArray($policy->toArray());

        self::assertSame($policy->fingerprint(), $restored->fingerprint());
        self::assertSame($policy->id, $restored->id);
    }

    #[Test]
    public function fromArrayRejectsSnapshotWithoutId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Policy::fromArray(['allowedSyntax' => ['phrase/strong' => true], 'allowedTags' => false]);
    }

    #[Test]
    public function fromArrayRejectsBrokenSyntaxMap(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Policy::fromArray([
            'id' => 'author',
            'allowedSyntax' => ['phrase/strong' => 'ano'],
            'allowedTags' => false,
        ]);
    }

    #[Test]
    public function contentHashDistinguishesContentExcerptBoundary(): void
    {
        // Posunutá hranice obsah/excerpt přes oddělovač nesmí dát stejný hash.
        self::assertNotSame(
            PolicyStore::contentHash("a\0b", 'c'),
            PolicyStore::contentHash('a', "b\0c"),
        );
    }

    #[Test]
    public function fromArrayRejectsBrokenAllowedTagsAttributes(): void
    {
        foreach ([['a' => 'href'], ['img' => 5], ['a' => ['href', 5]], ['a' => ['x' => 'href']]] as $tags) {
            try {
                Policy::fromArray([
                    'id' => 'author',
                    'allowedSyntax' => [],
                    'allowedTags' => $tags,
                ]);
                self::fail('Snapshot s rozbitými atributy nesmí projít: ' . json_encode($tags));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
