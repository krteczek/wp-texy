<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Texy\Texy;
use WpTexy\Policy;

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
}
