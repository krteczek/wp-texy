<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Texy\Texy;
use WpTexy\WpToTexyConfigTranslator;

final class TranslatorTest extends TestCase
{
    private WpToTexyConfigTranslator $translator;

    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['unfiltered_html', 'edit_posts'],
            2 => ['edit_posts'],
        ];
        $this->translator = new WpToTexyConfigTranslator();
    }

    #[Test]
    public function unfilteredHtmlAllowsEverything(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => true,
            'allowed_html' => [],
        ]);

        self::assertSame(true, $config['allowedTags']);
        self::assertSame(true, $config['allowedClasses']);
        self::assertSame(true, $config['allowedStyles']);
        self::assertSame(['html/tag' => true], $config['allowedSyntax']);
    }

    #[Test]
    public function userWithoutUnfilteredHtmlHasClosedClassesAndStyles(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => false,
            'allowed_html' => ['p' => true, 'b' => true],
        ]);

        self::assertSame(['p' => true, 'b' => true], $config['allowedTags']);
        self::assertSame(false, $config['allowedClasses']);
        self::assertSame(false, $config['allowedStyles']);
    }

    #[Test]
    public function attributesWithValueWhitelistAreNotAllowed(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => false,
            'allowed_html' => [
                'a' => ['href' => ['https://example.com'], 'title' => true],
            ],
        ]);

        // Texy neumí vyjádřit whitelist hodnot, proto se href nepovolí.
        self::assertSame(['title'], $config['allowedTags']['a']);
    }

    #[Test]
    public function globalAttributesAreTranslated(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => false,
            'allowed_html' => [
                '*' => ['class' => true],
                'p' => true,
                'em' => [],
            ],
        ]);

        self::assertSame(['class'], $config['allowedTags']['*']);
        self::assertSame(true, $config['allowedTags']['p']);
        self::assertSame([], $config['allowedTags']['em']);
    }

    #[Test]
    public function allowedTagsForUsesContextAndAuthor(): void
    {
        \WpTexyStubs::$kses = [
            'post' => ['p' => true],
            'comment' => ['b' => true],
        ];

        $tags = $this->translator->allowedTagsFor('comment', 2);

        self::assertSame(['b' => true], $tags);
        self::assertSame('comment', \WpTexyStubs::$lastKsesContext);
    }

    #[Test]
    public function unknownSyntaxIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('neexistuje/xyz');

        $this->translator->setTexyConfig(new Texy(), [
            'allowedTags' => false,
            'allowedSyntax' => ['neexistuje/xyz' => true],
        ]);
    }

    #[Test]
    public function missingClassesAndStylesAreClosed(): void
    {
        $texy = new Texy();

        $this->translator->setTexyConfig($texy, ['allowedTags' => ['p' => true]]);

        self::assertSame(['p' => true], $texy->htmlPolicy->allowedTags);
        self::assertSame(false, $texy->htmlPolicy->allowedClasses);
        self::assertSame(false, $texy->htmlPolicy->allowedStyles);
    }

    #[Test]
    public function invalidInputIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->translator->translate(['allowed_html' => []]);
    }
}
