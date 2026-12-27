<?php

declare(strict_types=1);

namespace WpTexy;

use LogicException;
use Texy\Syntax;

/**
 * Translates the author's identity into a security policy.
 *
 * WordPress is the source of truth: the author's capabilities decide the
 * profile and `wp_kses_allowed_html()` decides the allowed HTML. What
 * WordPress does not know is the capability → Texy syntax mapping; that
 * is the SYNTAX constant below, and the defaults will move to the
 * settings in the future (D12).
 *
 * Profiles are derived from the content author, never from the visitor.
 */
final class Profiles
{
    public const GUEST = 'guest';

    public const AUTHOR = 'author';

    public const TRUSTED = 'trusted';

    /** Profile definition version. Changing the profiles = a new version. */
    public const VERSION = 6;

    /**
     * Default map of Texy syntaxes per profile.
     *
     * The '*' key means "all built-in engine syntaxes"; an explicitly
     * listed syntax overrides this value (which is why trusted disables
     * `script`). A custom syntax must be listed specifically in the grant;
     * the wildcard is not enough.
     *
     * The AUTHOR profile deliberately has no HtmlComment: Texy's safe mode
     * disables HTML comments because they are output without escaping and
     * browsers also terminate them with the `--!>` sequence.
     *
     * @var array<string, array<string, bool>>
     */
    private const SYNTAX = [
        self::GUEST => [
            Syntax::Strong => true,
            Syntax::StrongEmphasis => true,
            Syntax::Emphasis => true,
            Syntax::EmphasisSingleAsterisk => true,
            Syntax::CodeSpan => true,
            Syntax::PhraseLink => true,
            // SpanQuotes carries the quoted-phrase syntax PhraseLink
            // needs; without it named links never parse for guests.
            Syntax::SpanQuotes => true,
            Syntax::AutolinkUrl => true,
            Syntax::AutolinkEmail => true,
            Syntax::BlockQuote => true,
            Syntax::HtmlEntity => true,
            Syntax::EscapedAsterisk => true,

            // lists: every Texy list type
            Syntax::List => true,
            Syntax::ListDecimal => true,
            Syntax::ListRoman => true,
            Syntax::ListAlpha => true,
            Syntax::DefinitionList => true,

            // code samples: Texy escapes them, raw HTML stays disallowed;
            // Delimited must be enabled, otherwise DelimitedCode does not work
            Syntax::FencedCode => true,
            Syntax::Delimited => true,
            Syntax::DelimitedCode => true,
            Syntax::DelimitedPre => true,
        ],
        self::AUTHOR => [
            // basic formatting
            Syntax::Strong => true,
            Syntax::StrongEmphasis => true,
            Syntax::Emphasis => true,
            Syntax::EmphasisSingleAsterisk => true,
            Syntax::CodeSpan => true,
            Syntax::PhraseLink => true,
            Syntax::AutolinkUrl => true,
            Syntax::AutolinkEmail => true,
            Syntax::BlockQuote => true,
            Syntax::List => true,
            Syntax::ListDecimal => true,
            Syntax::HtmlEntity => true,
            Syntax::EscapedAsterisk => true,

            // more formatting
            Syntax::Inserted => true,
            Syntax::Deleted => true,
            Syntax::Superscript => true,
            Syntax::Subscript => true,
            Syntax::SpanQuotes => true,
            Syntax::SpanTilde => true,
            Syntax::AbbreviationQuotes => true,
            Syntax::Abbreviation => true,

            // links and images
            Syntax::QuickLink => true,
            Syntax::WikiLink => true,
            Syntax::LinkDefinition => true,
            Syntax::Image => true,
            Syntax::ImageDefinition => true,
            Syntax::Figure => true,

            // blocks
            Syntax::HeadingSurrounded => true,
            Syntax::HeadingUnderlined => true,
            Syntax::HorizontalRule => true,
            Syntax::Table => true,
            Syntax::FencedCode => true,
            Syntax::Delimited => true,
            Syntax::DelimitedBare => true,
            Syntax::DelimitedPre => true,
            Syntax::DelimitedCode => true,
            Syntax::DelimitedComment => true,

            // lists
            Syntax::ListRoman => true,
            Syntax::ListAlpha => true,
            Syntax::DefinitionList => true,

            // raw HTML — only HtmlPolicy allows it, according to KSES
            Syntax::HtmlTag => true,
        ],
        self::TRUSTED => [
            '*' => true,
            // directives invoke closures; without a registered handler they have nothing to do
            Syntax::Directive => false,
        ],
    ];

    /** Tolerance for the author: without `unfiltered_html` KSES applies, but only to HTML. */
    public static function forUser(?int $userId = null, string $context = 'post'): Policy
    {
        return self::forProfile(self::profileId($userId ?? 0), $context);
    }

    /**
     * Current profile definition by its id.
     *
     * Serves as the ceiling for a stored snapshot: an `author` profile
     * snapshot must not allow more than today's `author` profile definition
     * allows, even if the author has meanwhile been promoted to `trusted`.
     * An unknown id falls back to the strictest profile (fail closed).
     */
    public static function forProfile(string $profile, string $context = 'post'): Policy
    {
        $syntax = self::syntaxMap();

        if ($profile === self::TRUSTED) {
            return new Policy(
                self::TRUSTED,
                $syntax[self::TRUSTED] ?? [],
                allowedTags: true,
                allowedClasses: true,
                allowedStyles: true,
                linkSchemes: '~https?:|mailto:|ftp:~A',
                version: self::VERSION,
                linkNoFollow: false,
            );
        }

        if ($profile === self::AUTHOR) {
            return new Policy(
                self::AUTHOR,
                $syntax[self::AUTHOR] ?? [],
                allowedTags: (new WpToTexyConfigTranslator())->allowedTagsWithoutUnfilteredHtml($context),
                version: self::VERSION,
            );
        }

        return new Policy(self::GUEST, $syntax[self::GUEST] ?? [], allowedTags: false, version: self::VERSION);
    }

    /**
     * Syntax map, extendable via the `wp_texy_grants` filter.
     * Invalid entries are discarded; an empty result falls back to the default.
     *
     * @return array<string, array<string, bool>>
     */
    private static function syntaxMap(): array
    {
        if (!function_exists('apply_filters')) {
            return self::SYNTAX;
        }

        try {
            $filtered = apply_filters('wp_texy_grants', self::SYNTAX);
        } catch (\Throwable $error) {
            // A throwing filter must not break the output; the built-in
            // profiles apply, never anything broader than the plugin code defines.
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log(sprintf(
                    'WP Texy!: the wp_texy_grants filter failed (%s): %s',
                    $error::class,
                    $error->getMessage(),
                ));
            }

            return self::SYNTAX;
        }

        if (!is_array($filtered)) {
            return self::SYNTAX;
        }

        $grants = [];

        foreach ($filtered as $profile => $syntaxes) {
            if (!is_string($profile) || !is_array($syntaxes)) {
                continue;
            }

            $clean = [];

            foreach ($syntaxes as $name => $enabled) {
                if (is_string($name) && is_bool($enabled)) {
                    $clean[$name] = $enabled;
                }
            }

            $grants[$profile] = $clean;
        }

        return $grants === [] ? self::SYNTAX : $grants;
    }

    /** Which profile applies? Fail closed: unknown user = guest. */
    private static function profileId(int $userId): string
    {
        if ($userId <= 0) {
            return self::GUEST;
        }

        if (!function_exists('user_can')) {
            throw new LogicException('The WordPress API is not available.');
        }

        if (user_can($userId, 'unfiltered_html')) {
            return self::TRUSTED;
        }

        if (user_can($userId, 'edit_posts')) {
            return self::AUTHOR;
        }

        return self::GUEST;
    }
}
