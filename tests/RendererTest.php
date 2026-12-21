<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Texy\InvalidInputException;
use Texy\Nodes\TextNode;
use Texy\Texy;
use WpTexy\Policy;
use WpTexy\Profiles;
use WpTexy\RenderConfig;
use WpTexy\Renderer;
use WpTexy\Settings;

final class RendererTest extends TestCase
{
    protected function setUp(): void
    {
        \WpTexyStubs::reset();
        \WpTexyStubs::$caps = [
            1 => ['unfiltered_html', 'edit_posts'],
            2 => ['edit_posts'],
        ];
        \WpTexyStubs::$kses = [
            'post' => ['p' => true, 'b' => true],
        ];
    }

    #[Test]
    public function rendersBasicSyntax(): void
    {
        $html = (new Renderer())->render('**tučné**', Profiles::forUser(0));

        self::assertStringContainsString('<strong>tučné</strong>', $html);
    }

    #[Test]
    public function respectsPolicyOfTheAuthor(): void
    {
        $source = "| A | B\n|---|---\n| 1 | 2";
        $renderer = new Renderer();

        self::assertStringNotContainsString('<table', $renderer->render($source, Profiles::forUser(0)));
        self::assertStringContainsString('<table', $renderer->render($source, Profiles::forUser(2)));
    }

    #[Test]
    public function usesQuotesOfTheRequestedLocale(): void
    {
        $renderer = new Renderer();

        $czech = $renderer->render('"ahoj"', Profiles::forUser(0), 'cs_CZ');
        $english = $renderer->render('"ahoj"', Profiles::forUser(0), 'en_US');

        self::assertStringContainsString('„', $czech);
        self::assertStringContainsString('“', $english);
    }

    #[Test]
    public function sourceLengthLimitIs160KiB(): void
    {
        self::assertSame(163840, Renderer::MAX_SOURCE_LENGTH);

        $html = (new Renderer())->render(
            str_repeat('a', Renderer::MAX_SOURCE_LENGTH),
            Profiles::forUser(0),
        );

        self::assertStringContainsString(str_repeat('a', Renderer::MAX_SOURCE_LENGTH), $html);
    }

    #[Test]
    public function rejectsTooLongSource(): void
    {
        $this->expectException(RuntimeException::class);

        (new Renderer())->render(
            str_repeat('a', Renderer::MAX_SOURCE_LENGTH + 1),
            Profiles::forUser(0),
        );
    }

    #[Test]
    public function rejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidInputException::class);

        (new Renderer())->render("\xFF", Profiles::forUser(0));
    }

    #[Test]
    public function rejectsNulByte(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Renderer())->render("text\0text", Profiles::forUser(0));
    }

    #[Test]
    public function fallbackShowsSourceAsText(): void
    {
        $html = Renderer::fallback('<script>alert(1)</script>');

        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function fallbackHidesDelimitedCommentBlocks(): void
    {
        $source = "Viditelny\n\n/--comment\nTAJNA POZNAMKA\n\\--\n\nKonec";
        $html = Renderer::fallback($source);

        self::assertStringContainsString('Viditelny', $html);
        self::assertStringContainsString('Konec', $html);
        self::assertStringNotContainsString('TAJNA', $html);
    }

    #[Test]
    public function fallbackHidesNestedAndUnclosedCommentBlocks(): void
    {
        $nested = "Pred\n\n/--comment\n/--code\nx\n\\--\nTAJNE DAL\n\\--\n\nPo";
        $html = Renderer::fallback($nested);

        self::assertStringContainsString('Po', $html);
        self::assertStringNotContainsString('TAJNE', $html);

        $unclosed = Renderer::fallback("Pred\n\n/--- COMMENT\nTAJNE AZ DO KONCE");

        self::assertStringContainsString('Pred', $unclosed);
        self::assertStringNotContainsString('TAJNE', $unclosed);
    }

    #[Test]
    public function excerptFallbackHidesDelimitedCommentBlocks(): void
    {
        $source = "Viditelna slova zde\n\n/--comment\n" . str_repeat('TAJNE ', 100);

        $html = Renderer::excerptFallback($source, 10);

        self::assertStringContainsString('Viditelna', $html);
        self::assertStringNotContainsString('TAJNE', $html);
    }

    #[Test]
    public function renderFunctionReturnsHtml(): void
    {
        $html = \wp_texy_render('**tučné**', ['author_id' => 0]);

        self::assertStringContainsString('<strong>', $html);
    }

    #[Test]
    public function renderFunctionUsesGivenRenderConfig(): void
    {
        $html = \wp_texy_render('### Nadpis', [
            'author_id' => 2,
            'render_config' => new RenderConfig(headingTop: 4),
        ]);

        self::assertStringContainsString('<h4>', $html);
    }

    #[Test]
    public function renderFunctionUsesPluginSettings(): void
    {
        \WpTexyStubs::$options[Settings::OPTION] = ['heading_top' => 5];

        $html = \wp_texy_render('### Nadpis', ['author_id' => 2]);

        self::assertStringContainsString('<h5>', $html);
    }

    #[Test]
    public function syntaxRegistrarsAreApplied(): void
    {
        $called = false;
        $registrar = static function (Texy $texy) use (&$called): void {
            $called = true;
            $texy->addInlineSyntax('test/custom', '~@@(.+?)@@~', static fn () => null);
        };

        (new Renderer([$registrar]))->render('text', Profiles::forUser(0));

        self::assertTrue($called);
    }

    #[Test]
    public function syntaxFilterIsUsedByRenderFunction(): void
    {
        $called = false;

        add_filter('wp_texy_syntaxes', static function (array $registrars) use (&$called): array {
            $registrars[] = static function (Texy $texy) use (&$called): void {
                $called = true;
            };

            return $registrars;
        });

        \wp_texy_render('text', ['author_id' => 0]);

        self::assertTrue($called);
    }

    #[Test]
    public function trustedWildcardDoesNotEnableUnGrantedCustomSyntax(): void
    {
        $registrar = static function (Texy $texy): void {
            $texy->addInlineSyntax(
                'test/custom',
                '~@@(.+?)@@~',
                static fn (mixed $context, array $matches): TextNode => new TextNode((string) ($matches[1] ?? '')),
            );
        };

        $policy = new Policy('trusted', ['*' => true, 'script' => false], true);
        $html = (new Renderer([$registrar]))->render('@@ahoj@@', $policy);

        self::assertStringContainsString('@@ahoj@@', $html);
    }

    #[Test]
    public function explicitlyGrantedCustomSyntaxIsEnabled(): void
    {
        $registrar = static function (Texy $texy): void {
            $texy->addInlineSyntax(
                'test/custom',
                '~@@(.+?)@@~',
                static fn (mixed $context, array $matches): TextNode => new TextNode((string) ($matches[1] ?? '')),
            );
        };

        $policy = new Policy(
            'trusted',
            ['*' => true, 'script' => false, 'test/custom' => true],
            true,
        );
        $html = (new Renderer([$registrar]))->render('@@ahoj@@', $policy);

        self::assertStringNotContainsString('@@', $html);
    }

    #[Test]
    public function renderFunctionFallsBackInsteadOfThrowing(): void
    {
        $html = \wp_texy_render("\xFF", ['author_id' => 0]);

        self::assertStringContainsString('wp-texy-fallback', $html);
    }

    #[Test]
    public function headingsStartBelowPageTitle(): void
    {
        $html = (new Renderer())->render('### Nadpis', Profiles::forUser(2));

        self::assertStringContainsString('<h2>', $html);
        self::assertStringNotContainsString('<h1>', $html);
    }

    #[Test]
    public function renderTextHasNoMarkup(): void
    {
        $text = (new Renderer())->renderText('**tučné** a *kurzíva*', Profiles::forUser(0));

        self::assertStringContainsString('tučné', $text);
        self::assertStringNotContainsString('<', $text);
        self::assertStringNotContainsString('**', $text);
    }

    #[Test]
    public function excerptHidesTexySyntax(): void
    {
        $html = (new Renderer())->excerpt(
            "**tučný text** a \"odkaz\":https://example.com.",
            Profiles::forUser(0),
        );

        self::assertStringStartsWith('<p class="wp-texy-excerpt">', $html);
        self::assertStringContainsString('tučný text', $html);
        self::assertStringNotContainsString('**', $html);
    }

    #[Test]
    public function excerptIsLimitedToWords(): void
    {
        $source = implode(' ', array_fill(0, 80, 'slovo'));

        $html = (new Renderer())->excerpt($source, Profiles::forUser(0), Renderer::DEFAULT_LOCALE, 10);

        self::assertStringEndsWith('…</p>', $html);

        $words = preg_split('/\s+/u', trim(strip_tags($html)), -1, PREG_SPLIT_NO_EMPTY);

        self::assertIsArray($words);
        self::assertCount(10, $words);
    }

    #[Test]
    public function excerptRendersOnlyBoundedSourceHead(): void
    {
        // Zdroj delší než excerpt limit se celý nerenderuje; text za
        // limitem se do výpisu nedostane ani při velkém počtu slov.
        $source = "Zacatek textu\n\n"
            . str_repeat("vypln ", 4000)
            . "\n\nZNACKA-ZA-LIMITEM";

        self::assertGreaterThan(Renderer::EXCERPT_SOURCE_LENGTH, strlen($source));

        $html = (new Renderer())->excerpt($source, Profiles::forUser(0), Renderer::DEFAULT_LOCALE, 200);

        self::assertStringContainsString('Zacatek', $html);
        self::assertStringNotContainsString('ZNACKA-ZA-LIMITEM', $html);
    }

    #[Test]
    public function excerptEscapesHtml(): void
    {
        $html = (new Renderer())->excerpt('<script>alert(1)</script>', Profiles::forUser(0));

        self::assertStringContainsString('&lt;script&gt;', $html);
    }
}
