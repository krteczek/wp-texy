<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;
use RuntimeException;
use Texy\Texy;

/**
 * Renders Texy source according to the chosen policy.
 *
 * The renderer is deliberately dumb: it reads nothing from WordPress, it
 * receives text, a policy, a locale and configuration. That makes it
 * testable without WP and the output always deterministic.
 *
 * Besides full HTML it also supports a text form (`renderText`) and a safe
 * text excerpt (`excerpt`) for archives, where raw Texy syntax must not
 * appear.
 */
final class Renderer
{
    /** Guard against pathological input (160 KiB, same as Texyla). */
    public const MAX_SOURCE_LENGTH = 163840;

    public const DEFAULT_LOCALE = 'cs';

    /** Default excerpt length in words. */
    public const EXCERPT_WORDS = 55;

    /**
     * How many source bytes are rendered at most for an excerpt.
     *
     * An excerpt needs only the beginning of the text; rendering the whole
     * source (up to 160 KiB) for every archive is wasteful and exploitable
     * work. For a post whose visible text starts only beyond this limit
     * (a long hidden block, code), the excerpt may be shorter or empty.
     */
    public const EXCERPT_SOURCE_LENGTH = 8192;

    /** @var list<string>|null */
    private static ?array $builtinSyntaxes = null;

    /**
     * Built-in Texy syntaxes; the wildcard in a policy covers only these.
     *
     * @return list<string>
     */
    public static function builtinSyntaxes(): array
    {
        if (self::$builtinSyntaxes === null) {
            self::$builtinSyntaxes = array_keys((new Texy())->allowedSyntax);
        }

        return self::$builtinSyntaxes;
    }

    /**
     * @param list<callable(Texy): void> $syntaxRegistrars
     *        Registrars of custom syntaxes; applied before the policy,
     *        so their syntaxes must be explicitly allowed by the policy.
     */
    public function __construct(
        private readonly array $syntaxRegistrars = [],
    ) {
    }

    public function render(
        string $source,
        Policy $policy,
        string $locale = self::DEFAULT_LOCALE,
        ?RenderConfig $config = null,
    ): string {
        return $this->createTexy($source, $policy, $locale, $config)->toHtml($source);
    }

    /**
     * Text form without HTML tags — for listings and previews.
     */
    public function renderText(
        string $source,
        Policy $policy,
        string $locale = self::DEFAULT_LOCALE,
        ?RenderConfig $config = null,
    ): string {
        return $this->createTexy($source, $policy, $locale, $config)->toText($source);
    }

    /**
     * Safe text excerpt: plain text from Texy, shortened and escaped.
     */
    public function excerpt(
        string $source,
        Policy $policy,
        string $locale = self::DEFAULT_LOCALE,
        int $words = self::EXCERPT_WORDS,
        ?RenderConfig $config = null,
    ): string {
        $text = $this->renderText(
            self::truncateSource($source, self::EXCERPT_SOURCE_LENGTH),
            $policy,
            $locale,
            $config,
        );
        $collapsed = preg_replace('/\s+/u', ' ', $text);
        $text = self::limitWords(trim($collapsed ?? $text), $words);

        return '<p class="wp-texy-excerpt">' . self::escape($text) . '</p>';
    }

    /**
     * Safe fallback output: the source is shown as text, never as HTML.
     *
     * Hidden `/--comment` blocks are removed from the output: on a
     * successful render the visitor does not see them, so they must not
     * see them on error either (typically source over the limit).
     */
    public static function fallback(string $source): string
    {
        return '<pre class="wp-texy-fallback">'
            . self::escape(self::stripDelimitedComments($source))
            . '</pre>';
    }

    /**
     * Fallback excerpt on error: only the beginning of the source as
     * escaped text.
     *
     * Neither an archive nor an excerpt may print the whole source on error
     * (it can exceed a megabyte); the same word count as a normal excerpt
     * is enough.
     */
    public static function excerptFallback(string $source, int $words = self::EXCERPT_WORDS): string
    {
        // Truncating before processing keeps the cost bounded even for a
        // pathologically long source; ENT_SUBSTITUTE replaces any broken
        // UTF-8 character at the boundary.
        // Hidden comment blocks are removed only after truncation: an
        // unclosed block at the boundary is discarded whole, so nothing
        // from it leaks.
        $head = self::stripDelimitedComments(substr($source, 0, 16384));
        $collapsed = preg_replace('/\s+/u', ' ', $head);
        $text = self::limitWords(trim($collapsed ?? $head), $words);

        return '<p class="wp-texy-excerpt wp-texy-fallback">' . self::escape($text) . '</p>';
    }

    private function createTexy(
        string $source,
        Policy $policy,
        string $locale,
        ?RenderConfig $config,
    ): Texy {
        if (strlen($source) > self::MAX_SOURCE_LENGTH) {
            throw new RuntimeException(sprintf(
                'Texy source is longer than %d bytes.',
                self::MAX_SOURCE_LENGTH,
            ));
        }

        if (str_contains($source, "\0")) {
            throw new InvalidArgumentException('Texy source contains a NUL byte.');
        }

        $config ??= new RenderConfig();

        $texy = new Texy();
        $texy->config->locale = $this->resolveLocale($texy, $locale);
        $texy->config->headingTop = $config->headingTop;
        $texy->config->typography = $config->typography;
        $texy->config->hyphenation = $config->hyphenation;

        // Custom syntaxes must be registered before the policy is applied;
        // the policy can then only allow or forbid them.
        $builtinSyntaxes = self::builtinSyntaxes();

        foreach ($this->syntaxRegistrars as $registrar) {
            $registrar($texy);
        }

        $policy->applyTo($texy);

        // The `*` wildcard applies only to built-in syntaxes. A custom syntax
        // must be explicitly allowed in the policy (typically via
        // wp_texy_grants).
        foreach (array_keys($texy->allowedSyntax) as $syntax) {
            if (!in_array($syntax, $builtinSyntaxes, true) && !$policy->explicitlyEnabled($syntax)) {
                $texy->allowedSyntax[$syntax] = false;
            }
        }

        return $texy;
    }

    /**
     * WordPress uses locales like `cs_CZ`, Texy only a short code.
     */
    private function resolveLocale(Texy $texy, string $locale): string
    {
        $short = strtolower(substr($locale, 0, 2));

        if ($short !== '' && array_key_exists($short, $texy->config->locales)) {
            return $short;
        }

        return self::DEFAULT_LOCALE;
    }

    /**
     * Truncates the source to at most $length bytes, preferably at a line
     * boundary, so neither a UTF-8 character nor line syntax is broken
     * in the middle.
     */
    private static function truncateSource(string $source, int $length): string
    {
        if (strlen($source) <= $length) {
            return $source;
        }

        $head = substr($source, 0, $length);
        $newline = strrpos($head, "\n");

        if ($newline !== false && $newline >= intdiv($length, 2)) {
            return substr($head, 0, $newline);
        }

        // Without a usable line boundary, at least remove any broken
        // UTF-8 character at the end, otherwise Texy would reject the
        // whole input.
        while ($head !== '' && (ord($head[strlen($head) - 1]) & 0xC0) === 0x80) {
            $head = substr($head, 0, -1);
        }

        if ($head !== '' && ord($head[strlen($head) - 1]) >= 0xC0) {
            $head = substr($head, 0, -1);
        }

        return $head;
    }

    /**
     * Removes `/--comment` blocks including nested delimited blocks.
     *
     * A line scanner tracks nesting depth: inside a comment block there may
     * be another `/--code`, and its `\--` does not end the comment. An
     * unclosed block is discarded up to the end of the input, just as Texy
     * does not render it.
     */
    private static function stripDelimitedComments(string $source): string
    {
        if (!str_contains($source, '/--')) {
            return $source;
        }

        $lines = preg_split('/(?<=\n)/', $source);

        if (!is_array($lines)) {
            return $source;
        }

        $kept = [];
        $depth = 0;

        foreach ($lines as $line) {
            if ($depth === 0) {
                if (preg_match('~^/--+[\t ]*comment(?:[\t ]|$)~i', $line) === 1) {
                    $depth = 1;
                    continue;
                }

                $kept[] = $line;
                continue;
            }

            if (preg_match('~^/--~', $line) === 1) {
                $depth++;
            } elseif (preg_match('~^\\\\--~', $line) === 1) {
                $depth--;
            }
        }

        return implode('', $kept);
    }

    private static function limitWords(string $text, int $words): string
    {
        if ($words < 1) {
            return '';
        }

        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        if (!is_array($parts) || count($parts) <= $words) {
            return $text;
        }

        return implode(' ', array_slice($parts, 0, $words)) . '…';
    }

    private static function escape(string $value): string
    {
        // ENT_SUBSTITUTE: invalid UTF-8 is replaced with U+FFFD instead of
        // htmlspecialchars() returning an empty string and losing content.
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
