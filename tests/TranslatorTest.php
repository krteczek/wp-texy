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

        // Ve WordPress KSES znamená true značku bez atributů, ne se všemi.
        self::assertSame(['p' => [], 'b' => []], $config['allowedTags']);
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
                '*' => ['class' => true, 'title' => true],
                'p' => true,
                'em' => [],
            ],
        ]);

        // class se netrusted autorovi nepřenáší, ostatní globální atributy ano.
        self::assertSame(['title'], $config['allowedTags']['*']);
        self::assertSame([], $config['allowedTags']['p']);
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

        self::assertSame(['b' => []], $tags);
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
    public function globalTrueIsDroppedAndEventAttributesAreForbidden(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => false,
            'allowed_html' => [
                '*' => true,
                'b' => true,
                'a' => ['href' => true, 'onclick' => true],
            ],
        ]);

        // '* => true' by v Texy znamenalo libovolný atribut všude.
        self::assertArrayNotHasKey('*', $config['allowedTags']);
        self::assertSame([], $config['allowedTags']['b']);
        self::assertSame(['href'], $config['allowedTags']['a']);
    }

    #[Test]
    public function classIdAndStyleAreRemovedForUntrusted(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => false,
            'allowed_html' => [
                '*' => ['class' => true, 'id' => true, 'style' => true, 'lang' => true],
                'div' => ['class' => true, 'id' => true, 'style' => true, 'title' => true],
            ],
        ]);

        self::assertSame(['lang'], $config['allowedTags']['*']);
        self::assertSame(['title'], $config['allowedTags']['div']);
    }

    #[Test]
    public function commentContextRenderStripsEventAttributes(): void
    {
        \WpTexyStubs::$kses = [
            'comment' => ['b' => true, 'strong' => true],
        ];

        $html = \wp_texy_render(
            '<b onclick="alert(5)">tucne</b>',
            ['author_id' => 2, 'context' => 'comment'],
        );

        self::assertStringContainsString('<b>tucne</b>', $html);
        self::assertStringNotContainsString('onclick', $html);
    }

    #[Test]
    public function authorRenderStripsClassIdAndStyleButTrustedKeepsThem(): void
    {
        \WpTexyStubs::$kses = [
            'post' => [
                '*' => ['class' => true, 'id' => true, 'style' => true, 'title' => true],
                'div' => ['class' => true, 'id' => true, 'style' => true, 'title' => true],
            ],
        ];

        $source = '<div id="wpadminbar" class="x" style="position:fixed;inset:0" title="t">overlay</div>';

        $authorHtml = \wp_texy_render($source, ['author_id' => 2]);

        self::assertStringContainsString('overlay', $authorHtml);
        self::assertStringNotContainsString('wpadminbar', $authorHtml);
        self::assertStringNotContainsString('class=', $authorHtml);
        self::assertStringNotContainsString('style=', $authorHtml);

        $trustedHtml = \wp_texy_render($source, ['author_id' => 1]);

        self::assertStringContainsString('id="wpadminbar"', $trustedHtml);
        self::assertStringContainsString('style="position:fixed;inset:0"', $trustedHtml);
    }

    #[Test]
    public function dangerousTagsFromKsesFilterAreNotTranslated(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => false,
            'allowed_html' => [
                'p' => true,
                'script' => true,
                'style' => true,
                'iframe' => ['src' => true, 'srcdoc' => true],
                'object' => ['data' => true],
                'embed' => ['src' => true],
                'meta' => ['http-equiv' => true, 'content' => true],
                'link' => ['rel' => true, 'href' => true],
                'base' => ['href' => true],
                'frame' => ['src' => true],
                'svg' => true,
                'math' => true,
            ],
        ]);

        self::assertSame(['p' => []], $config['allowedTags']);
    }

    #[Test]
    public function dangerousAttributesFromKsesFilterAreNotTranslated(): void
    {
        $config = $this->translator->translate([
            'unfiltered_html' => false,
            'allowed_html' => [
                '*' => ['srcdoc' => true, 'title' => true],
                'video' => ['src' => true, 'poster' => true],
                'div' => [
                    'data' => true,
                    'formaction' => true,
                    'ping' => true,
                    'action' => true,
                    'background' => true,
                    'xlink:href' => true,
                    'title' => true,
                ],
            ],
        ]);

        self::assertSame(['title'], $config['allowedTags']['*']);
        self::assertSame(['src'], $config['allowedTags']['video']);
        self::assertSame(['title'], $config['allowedTags']['div']);
    }

    #[Test]
    public function authorRenderStripsObjectIframeAndVideoPoster(): void
    {
        \WpTexyStubs::$kses = [
            'post' => [
                'object' => ['data' => true],
                'iframe' => ['srcdoc' => true],
                'video' => ['poster' => true],
                'meta' => ['http-equiv' => true, 'content' => true],
                'link' => ['rel' => true, 'href' => true],
            ],
        ];

        $source = '<object data="data:text/html,x"></object>'
            . '<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>'
            . '<video poster="javascript:alert(1)"></video>'
            . '<meta http-equiv="refresh" content="0;url=https://evil.example">'
            . '<link rel="stylesheet" href="https://evil.example/x.css">';

        $html = \wp_texy_render($source, ['author_id' => 2]);

        self::assertStringNotContainsString('<object', $html);
        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringNotContainsString('poster=', $html);
        self::assertStringNotContainsString('<meta', $html);
        self::assertStringNotContainsString('<link', $html);
    }

    #[Test]
    public function invalidInputIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->translator->translate(['allowed_html' => []]);
    }
}
