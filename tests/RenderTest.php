<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Texy\Texy;
use WpTexy\Policy;

/**
 * Bezpečnostní vlastnosti výstupu pro jednotlivé profily.
 */
final class RenderTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['unfiltered_html', 'edit_posts'],
            2 => ['edit_posts'],
        ];
        \WpTexyStubs::$kses = [
            'post' => ['p' => true, 'b' => true, 'strong' => true],
        ];
    }

    /**
     * @return list<array{int}>
     */
    public static function profiles(): array
    {
        return [
            [0],
            [2],
            [1],
        ];
    }

    #[Test]
    public function guestCannotInjectScript(): void
    {
        $html = $this->render(0, 'Text <script>alert(1)</script>');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    /**
     * @return list<array{string}>
     */
    public static function forbiddenTags(): array
    {
        return [
            ['textarea'],
            ['script'],
            ['style'],
            ['iframe'],
            ['title'],
            ['xmp'],
            ['form'],
            ['object'],
            ['button'],
            ['div'],
        ];
    }

    #[Test]
    #[DataProvider('forbiddenTags')]
    public function guestForbiddenTagsKeepTheirContent(string $tag): void
    {
        // Petr's live comment: <textarea> swallowed the whole text
        // between the tags. The guest render must escape the tag and
        // keep the content; no raw HTML may pass.
        $html = $this->render(0, "Před <{$tag}>obsah uvnitř</{$tag}> po");

        self::assertStringContainsString('obsah', $html);
        self::assertStringContainsString('uvnitř', $html);
        self::assertStringContainsString('&lt;' . $tag . '&gt;', $html);
        self::assertStringNotContainsString('<' . $tag . '>', $html);
        self::assertStringNotContainsString('</' . $tag . '>', $html);
    }

    #[Test]
    public function authorKeepsOnlyKsesAllowedTags(): void
    {
        $html = $this->render(2, '<b>tučné</b> <i>kurzíva</i>');

        self::assertStringContainsString('<b>tučné</b>', $html);
        self::assertStringNotContainsString('<i>', $html);
    }

    #[Test]
    public function trustedMayUseRawHtml(): void
    {
        $html = $this->render(1, '<script>alert(1)</script>');

        self::assertStringContainsString('<script>', $html);
    }

    #[Test]
    public function authorCannotUseClosedAttributesOrUncheckedUrlAttributes(): void
    {
        \WpTexyStubs::$kses = [
            'post' => [
                'div' => ['class' => true, 'id' => true, 'style' => true, 'title' => true],
                'video' => ['poster' => true],
                'img' => ['src' => true, 'longdesc' => true],
            ],
        ];

        $html = $this->render(
            2,
            '<div class="x" id="y" style="color:red" title="t">'
            . '<video poster="javascript:alert(1)"></video>'
            . '<img src="https://example.com/x.png" longdesc="javascript:alert(1)">'
            . '</div>',
        );

        self::assertStringContainsString('title="t"', $html);
        self::assertStringContainsString('src="https://example.com/x.png"', $html);
        self::assertStringNotContainsString('class=', $html);
        self::assertStringNotContainsString(' id=', $html);
        self::assertStringNotContainsString('style=', $html);
        self::assertStringNotContainsString('poster=', $html);
        self::assertStringNotContainsString('longdesc=', $html);
    }

    #[Test]
    public function trustedRawHtmlStillHonoursUrlPolicy(): void
    {
        $html = $this->render(
            1,
            '<div class="x" style="color:red" onclick="alert(1)">'
            . '<video poster="javascript:alert(1)"></video>'
            . '<video poster="https://example.com/poster.jpg"></video>'
            . '<img src="https://example.com/x.png" longdesc="javascript:alert(1)">'
            . '<img src="https://example.com/y.png" longdesc="https://example.com/desc">'
            . '<iframe srcdoc="<p>hi</p>"></iframe>'
            . '<a href="https://example.com" ping="https://tracker.example/ping">odkaz</a>'
            . '</div>',
        );

        self::assertStringContainsString('class="x"', $html);
        self::assertStringContainsString('style="color:red"', $html);
        self::assertStringContainsString('onclick="alert(1)"', $html);
        self::assertStringContainsString('srcdoc=', $html);
        self::assertStringContainsString('poster="https://example.com/poster.jpg"', $html);
        self::assertStringContainsString('longdesc="https://example.com/desc"', $html);
        self::assertStringNotContainsString('javascript:', $html);
        // ping is removed for everyone, trusted included.
        self::assertStringNotContainsString('ping=', $html);
    }

    #[Test]
    public function policyPassClosesAttributesEvenWithAllTagsAllowed(): void
    {
        $policy = new Policy(
            'test',
            ['*' => true],
            allowedTags: true,
            allowedClasses: false,
            allowedStyles: false,
        );
        $texy = new Texy();
        $policy->applyTo($texy);

        $html = $texy->toHtml(
            '<div class="x" id="y" style="color:red" onclick="alert(1)">X</div>'
            . '<iframe srcdoc="<p>hi</p>"></iframe>'
            . '<a href="https://example.com" ping="https://tracker.example/ping">odkaz</a>',
        );

        self::assertStringContainsString('<div>', $html);
        self::assertStringNotContainsString('class=', $html);
        self::assertStringNotContainsString('id=', $html);
        self::assertStringNotContainsString('style=', $html);
        // A wide allowedTags does not make the policy trusted.
        self::assertStringNotContainsString('onclick=', $html);
        self::assertStringNotContainsString('srcdoc=', $html);
        self::assertStringNotContainsString('ping=', $html);
    }

    #[Test]
    public function srcsetCandidatesAreCheckedIndividually(): void
    {
        \WpTexyStubs::$kses = [
            'post' => ['img' => ['src' => true, 'srcset' => true]],
        ];

        // Zakázané schéma jako druhý kandidát: Texy předá UrlPolicy celou
        // hodnotu a vidí jen relativní začátek. Celý atribut jde pryč.
        foreach ([1, 2] as $authorId) {
            $html = $this->render(
                $authorId,
                '<img src="/a.png" srcset="/small.png 1x, data:image/svg+xml;base64,PHN2Zz4= 2x">'
                . '<img src="/a.png" srcset="/small.png 1x, javascript:alert(1) 2x">',
            );
            self::assertStringNotContainsString('srcset=', $html);
            self::assertStringNotContainsString('data:', $html);
            self::assertStringNotContainsString('javascript:', $html);
        }

        // Relativní a https kandidáti zůstávají, i bez deskriptoru.
        $html = $this->render(
            2,
            '<img src="/a.png" srcset="https://example.com/b.png 2x, /small.png 1x">'
            . '<img src="/a.png" srcset="/a.png, /b.png 2x">',
        );
        self::assertStringContainsString('srcset="https://example.com/b.png 2x, /small.png 1x"', $html);
        self::assertStringContainsString('srcset="/a.png, /b.png 2x"', $html);
    }

    #[Test]
    public function policyPassFiltersRawClassAllowlist(): void
    {
        $policy = new Policy(
            'test',
            ['*' => true],
            allowedTags: true,
            allowedClasses: ['keep'],
            allowedStyles: false,
        );
        $texy = new Texy();
        $policy->applyTo($texy);

        $html = $texy->toHtml('<div class="keep drop" id="id" style="color:red">X</div>');

        self::assertStringContainsString('class="keep"', $html);
        self::assertStringNotContainsString('drop', $html);
        self::assertStringNotContainsString('id=', $html);
        self::assertStringNotContainsString('style=', $html);
    }

    #[Test]
    #[DataProvider('profiles')]
    public function javascriptUrlsAreNeverAllowed(int $authorId): void
    {
        $html = $this->render($authorId, '"odkaz":javascript:alert(1)');

        self::assertDoesNotMatchRegularExpression('~<a\b[^>]*javascript:~i', $html);
    }

    #[Test]
    #[DataProvider('profiles')]
    public function htmlLinksWithJavascriptAreRejected(int $authorId): void
    {
        $html = $this->render($authorId, '<a href="javascript:alert(1)">odkaz</a>');

        self::assertDoesNotMatchRegularExpression('~<a\b[^>]*javascript:~i', $html);
    }

    #[Test]
    public function codeBlockEscapesHtml(): void
    {
        $html = $this->render(2, "```php\necho \"<script>\";\n```");

        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function guestCodeBlocksEscapeCode(): void
    {
        $fenced = $this->render(0, "```php\n<?php echo \"<script>alert(1)</script>\";\n```");
        $delimited = $this->render(0, "/--code javascript\nconst x = \"</script>\";\n\\--");
        $pre = $this->render(0, "/--pre\n<b>x</b>\n\\--");

        self::assertStringContainsString('class="language-php"', $fenced);
        self::assertStringContainsString('&lt;?php', $fenced);
        self::assertStringContainsString('&lt;script&gt;', $fenced);
        self::assertStringNotContainsString('<script>', $fenced);
        self::assertStringContainsString('class="language-javascript"', $delimited);
        self::assertStringContainsString('&lt;/script&gt;', $delimited);
        self::assertStringNotContainsString('</script>', $delimited);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $pre);
    }

    #[Test]
    public function guestDelimitedHtmlDoesNotPass(): void
    {
        $html = $this->render(0, "/--html\n<b>tučné</b>\n\\--");

        self::assertStringNotContainsString('<b>tučné</b>', $html);
        self::assertStringContainsString('&lt;b&gt;', $html);
    }

    #[Test]
    public function guestCanUseEveryListType(): void
    {
        // Petr's live comment example: bullets, then a decimal list.
        $html = $this->render(
            0,
            "- odrážka\n- druhá **odrážka**\n  - vnořená\n\n1) první\n2) druhá",
        );
        self::assertStringContainsString('<ul>', $html);
        self::assertStringContainsString('<ol>', $html);
        self::assertStringContainsString('<li>první</li>', $html);
        self::assertStringContainsString('<li>druhá</li>', $html);

        self::assertStringContainsString('<ol>', $this->render(0, "1. první\n2. druhá"));

        $roman = $this->render(0, "I. první\nII. druhá");
        self::assertStringContainsString('list-style-type:upper-roman', $roman);
        self::assertStringContainsString(
            'list-style-type:upper-roman',
            $this->render(0, "I) první\nII) druhá"),
        );

        self::assertStringContainsString(
            'list-style-type:lower-alpha',
            $this->render(0, "a) první\nb) druhá"),
        );
        self::assertStringContainsString(
            'list-style-type:upper-alpha',
            $this->render(0, "A) první\nB) druhá"),
        );

        $definition = $this->render(0, "Termín:\n\t- definice");
        self::assertStringContainsString('<dl>', $definition);
        self::assertStringContainsString('<dt>Termín</dt>', $definition);
        self::assertStringContainsString('<dd>definice</dd>', $definition);
    }

    #[Test]
    public function guestCanUseNamedLinks(): void
    {
        // Live guest comment on wp.krteczek.cz: without SpanQuotes the
        // quoted link syntax stayed literal, only the URL autolinked.
        $html = $this->render(0, '"Texy":https://texy.deegee.dev');

        self::assertStringContainsString(
            '<a href="https://texy.deegee.dev" rel="nofollow">Texy</a>',
            $html,
        );
    }

    #[Test]
    public function guestStillCannotUseHeadingsOrImages(): void
    {
        self::assertStringNotContainsString('<h3', $this->render(0, '### nadpis'));
        self::assertStringNotContainsString('<img', $this->render(0, '[* /x.png *]'));
    }

    #[Test]
    public function guestCannotUseTablesButAuthorCan(): void
    {
        $source = "| A | B\n|---|---\n| 1 | 2";

        self::assertStringNotContainsString('<table', $this->render(0, $source));
        self::assertStringContainsString('<table', $this->render(2, $source));
    }

    #[Test]
    public function policyFunctionDefaultsToGuest(): void
    {
        $policy = \wp_texy_policy();

        self::assertSame('guest', $policy->id);
        self::assertSame(false, $policy->allowedTags);
    }

    private function render(int $authorId, string $source): string
    {
        $policy = \wp_texy_policy(['author_id' => $authorId]);
        $texy = new Texy();
        $policy->applyTo($texy);

        return $texy->toHtml($source);
    }
}
