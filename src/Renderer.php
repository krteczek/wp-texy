<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;
use RuntimeException;
use Texy\Texy;

/**
 * Vykreslí Texy zdroj podle zvolené politiky.
 *
 * Renderer je záměrně hloupý: nic nečte z WordPressu, dostane text,
 * politiku, locale a konfiguraci. Díky tomu jde testovat bez WP
 * a výstup je vždy deterministický.
 *
 * Kromě plného HTML umí i textovou podobu (`renderText`) a bezpečný
 * textový výpis (`excerpt`) pro archivy, kde se surová Texy syntaxe
 * nesmí objevit.
 */
final class Renderer
{
    /** Pojistka proti patologickému vstupu (160 KiB, shodně s Texylou). */
    public const MAX_SOURCE_LENGTH = 163840;

    public const DEFAULT_LOCALE = 'cs';

    /** Výchozí délka textového výpisu ve slovech. */
    public const EXCERPT_WORDS = 55;

    /** @var list<string>|null */
    private static ?array $builtinSyntaxes = null;

    /**
     * Vestavěné syntaxe Texy; wildcard v politice kryje jen tyto.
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
     *        Registrátoři vlastních syntaxí; aplikují se před politikou,
     *        takže jejich syntaxe musí politika výslovně povolit.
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
     * Textová podoba bez HTML značek — pro výpisy a náhledy.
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
     * Bezpečný textový výpis: plain text z Texy, zkrácený a escapovaný.
     */
    public function excerpt(
        string $source,
        Policy $policy,
        string $locale = self::DEFAULT_LOCALE,
        int $words = self::EXCERPT_WORDS,
        ?RenderConfig $config = null,
    ): string {
        $text = $this->renderText($source, $policy, $locale, $config);
        $collapsed = preg_replace('/\s+/u', ' ', $text);
        $text = self::limitWords(trim($collapsed ?? $text), $words);

        return '<p class="wp-texy-excerpt">' . self::escape($text) . '</p>';
    }

    /**
     * Bezpečný náhradní výstup: zdroj se zobrazí jako text, nikdy jako HTML.
     */
    public static function fallback(string $source): string
    {
        return '<pre class="wp-texy-fallback">' . self::escape($source) . '</pre>';
    }

    /**
     * Náhradní výpis při chybě: jen začátek zdroje jako escapovaný text.
     *
     * Archiv ani excerpt nesmí při chybě vypsat celý zdroj (může mít
     * přes megabajt); stačí stejný počet slov jako u běžného výpisu.
     */
    public static function excerptFallback(string $source, int $words = self::EXCERPT_WORDS): string
    {
        // Oříznutí před zpracováním drží náklady i u patologicky dlouhého zdroje;
        // případný rozbitý UTF-8 znak na hranici nahradí ENT_SUBSTITUTE.
        $head = substr($source, 0, 16384);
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
                'Texy zdroj je delší než %d bajtů.',
                self::MAX_SOURCE_LENGTH,
            ));
        }

        if (str_contains($source, "\0")) {
            throw new InvalidArgumentException('Texy zdroj obsahuje NUL bajt.');
        }

        $config ??= new RenderConfig();

        $texy = new Texy();
        $texy->config->locale = $this->resolveLocale($texy, $locale);
        $texy->config->headingTop = $config->headingTop;
        $texy->config->typography = $config->typography;
        $texy->config->hyphenation = $config->hyphenation;

        // Vlastní syntaxe musí být zaregistrované před aplikací politiky;
        // politika je pak může jen povolit nebo zakázat.
        $builtinSyntaxes = self::builtinSyntaxes();

        foreach ($this->syntaxRegistrars as $registrar) {
            $registrar($texy);
        }

        $policy->applyTo($texy);

        // Wildcard `*` platí jen pro vestavěné syntaxe. Vlastní syntaxe musí
        // být v politice výslovně povolená (typicky přes wp_texy_grants).
        foreach (array_keys($texy->allowedSyntax) as $syntax) {
            if (!in_array($syntax, $builtinSyntaxes, true) && !$policy->explicitlyEnabled($syntax)) {
                $texy->allowedSyntax[$syntax] = false;
            }
        }

        return $texy;
    }

    /**
     * WordPress používá locale typu `cs_CZ`, Texy jen krátký kód.
     */
    private function resolveLocale(Texy $texy, string $locale): string
    {
        $short = strtolower(substr($locale, 0, 2));

        if ($short !== '' && array_key_exists($short, $texy->config->locales)) {
            return $short;
        }

        return self::DEFAULT_LOCALE;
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
        // ENT_SUBSTITUTE: nevalidní UTF-8 se nahradí znakem U+FFFD místo
        // toho, aby htmlspecialchars() vrátil prázdný řetězec a obsah ztratil.
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
