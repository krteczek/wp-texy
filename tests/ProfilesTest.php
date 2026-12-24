<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WpTexy\Profiles;

final class ProfilesTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['unfiltered_html', 'edit_posts'],
            2 => ['edit_posts'],
            3 => ['read'],
        ];
        \WpTexyStubs::$kses = [
            'post' => ['p' => true, 'b' => true],
        ];
    }

    #[Test]
    public function withoutUserTheStrictestProfileIsUsed(): void
    {
        $policy = Profiles::forUser();

        self::assertSame(Profiles::GUEST, $policy->id);
        self::assertSame(false, $policy->allowedTags);
        self::assertFalse($policy->syntaxEnabled('table'));
        self::assertFalse($policy->syntaxEnabled('html/tag'));
    }

    #[Test]
    public function userWithoutEditCapabilityIsGuest(): void
    {
        self::assertSame(Profiles::GUEST, Profiles::forUser(3)->id);
    }

    #[Test]
    public function editorWithoutUnfilteredHtmlIsAuthor(): void
    {
        $policy = Profiles::forUser(2);

        self::assertSame(Profiles::AUTHOR, $policy->id);
        self::assertSame(['p' => [], 'b' => []], $policy->allowedTags);
        self::assertSame(false, $policy->allowedClasses);
        self::assertSame(false, $policy->allowedStyles);
    }

    #[Test]
    public function unfilteredHtmlUserIsTrusted(): void
    {
        $policy = Profiles::forUser(1);

        self::assertSame(Profiles::TRUSTED, $policy->id);
        self::assertSame(true, $policy->allowedTags);
        self::assertSame(true, $policy->allowedClasses);
        self::assertSame(true, $policy->allowedStyles);
        self::assertTrue($policy->syntaxEnabled('table'));
        self::assertTrue($policy->syntaxEnabled('image'));
        self::assertFalse($policy->syntaxEnabled('script'));
    }

    #[Test]
    public function authorGetsTextSyntaxButNotDirectives(): void
    {
        $policy = Profiles::forUser(2);

        self::assertTrue($policy->syntaxEnabled('table'));
        self::assertTrue($policy->syntaxEnabled('image'));
        self::assertTrue($policy->syntaxEnabled('html/tag'));
        self::assertFalse($policy->syntaxEnabled('script'));
    }

    #[Test]
    public function guestHasOnlyBasicSyntax(): void
    {
        $policy = Profiles::forUser(0);

        self::assertTrue($policy->syntaxEnabled('phrase/strong'));
        self::assertTrue($policy->syntaxEnabled('blockquote'));
        // Every Texy list type is allowed for guests.
        self::assertTrue($policy->syntaxEnabled('list'));
        self::assertTrue($policy->syntaxEnabled('list/decimal'));
        self::assertTrue($policy->syntaxEnabled('list/roman'));
        self::assertTrue($policy->syntaxEnabled('list/alpha'));
        self::assertTrue($policy->syntaxEnabled('list/definition'));
        self::assertTrue($policy->syntaxEnabled('fenced-code'));
        self::assertTrue($policy->syntaxEnabled('blocks'));
        self::assertTrue($policy->syntaxEnabled('block/code'));
        self::assertTrue($policy->syntaxEnabled('block/pre'));
        self::assertFalse($policy->syntaxEnabled('block/html'));
        self::assertFalse($policy->syntaxEnabled('block/comment'));
        self::assertFalse($policy->syntaxEnabled('table'));
        self::assertFalse($policy->syntaxEnabled('image'));
        self::assertFalse($policy->syntaxEnabled('heading/surrounded'));
    }
}
