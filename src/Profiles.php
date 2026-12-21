<?php

declare(strict_types=1);

namespace WpTexy;

use LogicException;
use Texy\Syntax;

/**
 * Převádí identitu autora na bezpečnostní politiku.
 *
 * Zdroj pravdy je WordPress: capability autora rozhoduje o profilu
 * a `wp_kses_allowed_html()` o povoleném HTML. Co WordPress nezná,
 * je mapování capability → Texy syntaxe; to je konstanta SYNTAX níže
 * a výchozí hodnoty se v budoucnu přesunou do nastavení (D12).
 *
 * Profily se odvozují od autora obsahu, nikdy od návštěvníka.
 */
final class Profiles
{
    public const GUEST = 'guest';

    public const AUTHOR = 'author';

    public const TRUSTED = 'trusted';

    /** Verze definice profilů. Změna profilů = nová verze. */
    public const VERSION = 3;

    /**
     * Výchozí mapa Texy syntaxí per profil.
     *
     * Klíč '*' znamená „všechny vestavěné syntaxe enginu"; výslovně uvedená
     * syntaxe tuto hodnotu přebije (proto trusted vypíná `script`). Vlastní
     * syntaxe musí být v grantu uvedená konkrétně, nestačí wildcard.
     *
     * Profil AUTHOR záměrně nemá HtmlComment: bezpečný režim Texy HTML
     * komentáře vypíná, protože se vypisují bez escapování a prohlížeče
     * je ukončují i sekvencí `--!>`.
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
            Syntax::AutolinkUrl => true,
            Syntax::AutolinkEmail => true,
            Syntax::BlockQuote => true,
            Syntax::List => true,
            Syntax::ListDecimal => true,
            Syntax::HtmlEntity => true,
            Syntax::EscapedAsterisk => true,
        ],
        self::AUTHOR => [
            // základní formátování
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

            // další formátování
            Syntax::Inserted => true,
            Syntax::Deleted => true,
            Syntax::Superscript => true,
            Syntax::Subscript => true,
            Syntax::SpanQuotes => true,
            Syntax::SpanTilde => true,
            Syntax::AbbreviationQuotes => true,
            Syntax::Abbreviation => true,

            // odkazy a obrázky
            Syntax::QuickLink => true,
            Syntax::WikiLink => true,
            Syntax::LinkDefinition => true,
            Syntax::Image => true,
            Syntax::ImageDefinition => true,
            Syntax::Figure => true,

            // bloky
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

            // seznamy
            Syntax::ListRoman => true,
            Syntax::ListAlpha => true,
            Syntax::DefinitionList => true,

            // surové HTML — povolí ho až HtmlPolicy podle KSES
            Syntax::HtmlTag => true,
        ],
        self::TRUSTED => [
            '*' => true,
            // direktivy spouštějí closures; bez registrovaného handleru nemají co dělat
            Syntax::Directive => false,
        ],
    ];

    /** Tolerance pro autora: bez `unfiltered_html` platí KSES, ale jen pro HTML. */
    public static function forUser(?int $userId = null, string $context = 'post'): Policy
    {
        return self::forProfile(self::profileId($userId ?? 0), $context);
    }

    /**
     * Aktuální definice profilu podle jeho id.
     *
     * Slouží jako strop uloženého snapshotu: snapshot profilu `author`
     * nesmí povolit víc, než dnes povoluje definice profilu `author`,
     * ani když byl mezitím autor povýšen na `trusted`. Neznámé id
     * spadne na nejpřísnější profil (fail closed).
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
     * Mapa syntaxí s možností rozšíření filtrem `wp_texy_grants`.
     * Neplatné položky se zahazují; prázdný výsledek se vrací k výchozímu.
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
            // Házející filtr nesmí shodit výstup; platí vestavěné profily,
            // nikdy nic širšího, než definuje kód pluginu.
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log(sprintf(
                    'WP Texy!: filtr wp_texy_grants selhal (%s): %s',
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

    /** O jaký profil jde? Fail closed: neznámý uživatel = host. */
    private static function profileId(int $userId): string
    {
        if ($userId <= 0) {
            return self::GUEST;
        }

        if (!function_exists('user_can')) {
            throw new LogicException('WordPress API není dostupné.');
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
