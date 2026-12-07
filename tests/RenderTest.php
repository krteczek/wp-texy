<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Texy\Texy;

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
