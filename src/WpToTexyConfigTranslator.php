<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;
use LogicException;
use Texy\Texy;

/**
 * Převádí nastavení a oprávnění WordPressu
 * do konfigurace Texy 4.x.
 *
 * Postup:
 * 1. getWordPressConfig() – získá nastavení WordPressu (kontext + autor).
 * 2. translate()         – převede nastavení do konfigurace Texy.
 * 3. setTexyConfig()     – nastaví konfiguraci konkrétní Texy instance.
 *
 * Kontext (`post`, `comment`, …) určuje, který KSES whitelist se použije.
 * Autor určuje, zda platí `unfiltered_html`. Bez autora se použije
 * aktuální uživatel; v renderu se vždy předává autor obsahu.
 */
final class WpToTexyConfigTranslator
{
    /**
     * Značky, které v Texy obsahu netrusted autora nemají co dělat.
     *
     * Formulářové prvky KSES povolí (jsou součástí
     * `wp_kses_allowed_html('post')`), ale v Texy zdroji jsou téměř
     * vždy chyba. Zbytek výchozí KSES whitelist nemá; kdyby ho filtr
     * `wp_kses_allowed_html` přidal, Texy u těchto značek nekontroluje
     * hodnoty atributů protokolem jako KSES (`<object data>`,
     * `<iframe srcdoc>`, `<meta http-equiv="refresh">`…), takže by
     * prošly bez hodnotových kontrol. Proto se nepřenášejí nikdy.
     */
    private const FORBIDDEN_TAGS = [
        // Formuláře.
        'form', 'input', 'textarea', 'button', 'select', 'option',
        'optgroup', 'fieldset', 'legend', 'label', 'datalist', 'output',
        'keygen', 'isindex',
        // Aktivní a vložený obsah, přesměrování, cizí dokumenty.
        'script', 'style', 'iframe', 'object', 'embed', 'applet',
        'meta', 'link', 'base', 'frame', 'frameset', 'portal',
        'fencedframe', 'svg', 'math', 'template', 'noscript', 'title',
        'head', 'body', 'html', 'xmp', 'noembed', 'noframes', 'plaintext',
    ];

    /**
     * Atributy, které netrusted autor nesmí zapsat ani přes surové HTML.
     *
     * `allowedClasses`/`allowedStyles = false` v Texy hlídá jen modifikátory
     * syntaxe, ne atributy v surovém HTML. Bez tohoto zákazu by autor mohl
     * libovolným `style` překrýt rozhraní webu a libovolným `id`/`class`
     * napodobit prvky administrace, i když mu WordPress `style` hodnotově
     * filtruje a Texy politika třídy a styly zakazuje.
     *
     * Zbytek jsou atributy, jejichž hodnoty Texy nekontroluje protokolem
     * jako KSES: `srcdoc` nese celý HTML dokument, `poster`/`data` a
     * další URL atributy by prošly i s `javascript:`/`data:` schématem
     * a `formaction`/`ping`/`action` míří mimo obsah příspěvku.
     * `href`/`src` tu nejsou: ty Texy URL politika kontroluje.
     */
    private const FORBIDDEN_ATTRIBUTES = [
        'class', 'id', 'style',
        'srcdoc', 'formaction', 'ping', 'action', 'poster', 'data',
        'background', 'longdesc', 'usemap', 'profile', 'manifest',
        'code', 'codebase', 'archive', 'classid', 'dynsrc', 'lowsrc',
        'icon', 'xlink:href',
    ];

    /**
     * Získá oprávnění autora a seznam povolených HTML značek
     * pro daný KSES kontext.
     *
     * @return array{unfiltered_html: bool, allowed_html: array<string, mixed>}
     */
    public function getWordPressConfig(?int $userId = null, string $context = 'post'): array
    {
        if (!function_exists('wp_kses_allowed_html')) {
            throw new LogicException('WordPress API není dostupné.');
        }

        if ($userId === null && !function_exists('current_user_can')) {
            throw new LogicException('WordPress API není dostupné.');
        }

        if ($userId !== null && !function_exists('user_can')) {
            throw new LogicException('WordPress API není dostupné.');
        }

        $unfilteredHtml = $userId === null
            ? current_user_can('unfiltered_html')
            : user_can($userId, 'unfiltered_html');

        return [
            'unfiltered_html' => $unfilteredHtml,
            'allowed_html' => wp_kses_allowed_html($context),
        ];
    }

    /**
     * Přeloží konfiguraci WordPressu do konfigurace Texy.
     *
     * `allowedSyntax` je jen doplněk pro `setTexyConfig()` (surové HTML);
     * profilovou mapu syntaxí sestavuje `Profiles` podle capability.
     *
     * @param array<string, mixed> $wordpressConfig
     * @return array{
     *     allowedSyntax: array<string, bool>,
     *     allowedTags: bool|array<string, bool|list<string>>,
     *     allowedClasses: bool,
     *     allowedStyles: bool
     * }
     */
    public function translate(array $wordpressConfig): array
    {
        if (
            !isset($wordpressConfig['unfiltered_html'])
            || !is_bool($wordpressConfig['unfiltered_html'])
        ) {
            throw new InvalidArgumentException(
                'Chybí platná informace o oprávnění unfiltered_html.',
            );
        }

        if (
            !isset($wordpressConfig['allowed_html'])
            || !is_array($wordpressConfig['allowed_html'])
        ) {
            throw new InvalidArgumentException(
                'Chybí platný seznam povoleného HTML.',
            );
        }

        // Uživatel s unfiltered_html může používat libovolné HTML
        // a WordPress mu třídy ani styly neomezuje.
        if ($wordpressConfig['unfiltered_html']) {
            $allowedTags = true;
            $allowedClasses = true;
            $allowedStyles = true;
        } else {
            $allowedTags = $this->translateAllowedTags($wordpressConfig['allowed_html']);
            $allowedClasses = false;
            $allowedStyles = false;
        }

        return [
            'allowedSyntax' => [
                'html/tag' => true,
            ],
            'allowedTags' => $allowedTags,
            'allowedClasses' => $allowedClasses,
            'allowedStyles' => $allowedStyles,
        ];
    }

    /**
     * Vrátí jen seznam povolených HTML značek pro daný kontext a autora.
     *
     * @return bool|array<string, bool|list<string>>
     */
    public function allowedTagsFor(string $context = 'post', ?int $userId = null): bool|array
    {
        $config = $this->translate($this->getWordPressConfig($userId, $context));

        return $config['allowedTags'];
    }

    /**
     * Povolené HTML značky pro autora bez `unfiltered_html`.
     *
     * Na rozdíl od allowedTagsFor() se neptá žádného konkrétního uživatele;
     * slouží jako strop profilu `author` při kontrole uloženého snapshotu.
     *
     * @return array<string, list<string>>
     */
    public function allowedTagsWithoutUnfilteredHtml(string $context = 'post'): array
    {
        if (!function_exists('wp_kses_allowed_html')) {
            throw new LogicException('WordPress API není dostupné.');
        }

        return $this->translateAllowedTags(wp_kses_allowed_html($context));
    }

    /**
     * Nastaví přeloženou konfiguraci do Texy instance.
     *
     * Neznámá syntaxe je chyba, ne tiché ignorování: překlep v profilu
     * by jinak znamenal, že se „nic nestalo“.
     *
     * @param array{
     *     allowedTags: bool|array<string, bool|list<string>>,
     *     allowedClasses?: bool|list<string>,
     *     allowedStyles?: bool|list<string>,
     *     allowedSyntax?: array<string, bool>
     * } $texyConfig
     */
    public function setTexyConfig(Texy $texy, array $texyConfig): void
    {
        if (
            !array_key_exists('allowedTags', $texyConfig)
            || (
                !is_bool($texyConfig['allowedTags'])
                && !is_array($texyConfig['allowedTags'])
            )
        ) {
            throw new InvalidArgumentException('Neplatná konfigurace allowedTags.');
        }

        if (isset($texyConfig['allowedSyntax'])) {
            if (!is_array($texyConfig['allowedSyntax'])) {
                throw new InvalidArgumentException('Neplatná konfigurace allowedSyntax.');
            }

            foreach ($texyConfig['allowedSyntax'] as $key => $value) {
                if (!is_string($key) || !is_bool($value)) {
                    throw new InvalidArgumentException(
                        'Položka allowedSyntax musí být typu syntaxe => bool.',
                    );
                }

                if (!array_key_exists($key, $texy->allowedSyntax)) {
                    throw new InvalidArgumentException(sprintf(
                        'Neznámá Texy syntaxe "%s".',
                        $key,
                    ));
                }

                $texy->allowedSyntax[$key] = $value;
            }
        }

        $texy->htmlPolicy->allowedTags = $texyConfig['allowedTags'];
        // Chybějící pravidla se zavírají, nikdy neotvírají.
        $texy->htmlPolicy->allowedClasses = $texyConfig['allowedClasses'] ?? false;
        $texy->htmlPolicy->allowedStyles = $texyConfig['allowedStyles'] ?? false;
    }

    /**
     * Provede celý proces: WordPress → překlad → Texy.
     */
    public function configure(Texy $texy, string $context = 'post', ?int $userId = null): void
    {
        $wordpressConfig = $this->getWordPressConfig($userId, $context);

        $texyConfig = $this->translate($wordpressConfig);

        $this->setTexyConfig($texy, $texyConfig);
    }

    /**
     * Přeloží seznam povolených HTML značek a atributů.
     *
     * Pozor na opačnou sémantiku hodnoty `true`: ve WordPress KSES znamená
     * `'b' => true` značku bez atributů, v Texy `allowedTags` naopak značku
     * se všemi atributy. Překlad proto `true` převádí na prázdný seznam
     * a globální `'*' => true` zahazuje úplně; jinak by prošel například
     * `<b onclick="...">` z kontextu `comment`.
     *
     * @param array<array-key, mixed> $allowedHtml
     * @return array<string, list<string>>
     */
    private function translateAllowedTags(array $allowedHtml): array
    {
        $translated = [];

        // Globální atributy, které platí pro všechny značky.
        if (isset($allowedHtml['*'])) {
            $globalAttributes = $this->translateAttributes($allowedHtml['*']);

            if ($globalAttributes !== []) {
                $translated['*'] = $globalAttributes;
            }
        }

        foreach ($allowedHtml as $tag => $attributes) {
            if (
                !is_string($tag)
                || $tag === '*'
                || in_array($tag, self::FORBIDDEN_TAGS, true)
                || preg_match('/^[a-z][a-z0-9:-]*$/D', $tag) !== 1
            ) {
                continue;
            }

            $translated[$tag] = array_values(
                array_unique($this->translateAttributes($attributes)),
            );
        }

        return $translated;
    }

    /**
     * Přeloží atributy jedné HTML značky.
     *
     * WordPress může u atributu definovat také konkrétní
     * povolené hodnoty. Ty Texy allowedTags neumí vyjádřit,
     * proto takové atributy nepovolujeme. Hodnota `true` u celé značky
     * znamená ve WordPressu „bez atributů“, tedy prázdný seznam.
     *
     * @return list<string>
     */
    private function translateAttributes(mixed $attributes): array
    {
        if (!is_array($attributes)) {
            return [];
        }

        $translated = [];

        foreach ($attributes as $attribute => $allowed) {
            if (
                is_string($attribute)
                && preg_match('/^[a-z][a-z0-9:_-]*$/D', $attribute) === 1
                && !in_array($attribute, self::FORBIDDEN_ATTRIBUTES, true)
                // Atributy on* jsou obsluhy událostí; netrusted autor je
                // nesmí dostat ani tehdy, když je filtr do KSES přidá.
                && !str_starts_with($attribute, 'on')
                && $allowed === true
            ) {
                $translated[] = $attribute;
            }
        }

        return $translated;
    }
}
