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
 * 1. getWordPressConfig() – získá nastavení WordPressu.
 * 2. translate()         – převede nastavení do konfigurace Texy.
 * 3. setTexyConfig()     – nastaví konfiguraci konkrétní Texy instance.
 */
final class WpToTexyConfigTranslator
{
    /**
     * Získá aktuální oprávnění uživatele
     * a seznam povolených HTML značek WordPressu.
     */
    public function getWordPressConfig(): array
    {
        if (
            !function_exists('current_user_can')
            || !function_exists('wp_kses_allowed_html')
        ) {
            throw new LogicException(
                'WordPress API není dostupné.'
            );
        }

        return [
            'unfiltered_html' => current_user_can('unfiltered_html'),
            'allowed_html'    => wp_kses_allowed_html('post'),
        ];
    }

    /**
     * Přeloží konfiguraci WordPressu do konfigurace Texy.
     */
    public function translate(array $wordpressConfig): array
    {
        if (
            !isset($wordpressConfig['unfiltered_html'])
            || !is_bool($wordpressConfig['unfiltered_html'])
        ) {
            throw new InvalidArgumentException(
                'Chybí platná informace o oprávnění unfiltered_html.'
            );
        }

        if (
            !isset($wordpressConfig['allowed_html'])
            || !is_array($wordpressConfig['allowed_html'])
        ) {
            throw new InvalidArgumentException(
                'Chybí platný seznam povoleného HTML.'
            );
        }

        // Uživatel s unfiltered_html může používat libovolné HTML.
        if ($wordpressConfig['unfiltered_html']) {
            $allowedTags = true;
        } else {
            $allowedTags = $this->translateAllowedTags(
                $wordpressConfig['allowed_html']
            );
        }

        return [
            'allowedSyntax' => [
                'html/tag' => true,
            ],
            'allowedTags' => $allowedTags,
        ];
    }

    /**
     * Nastaví přeloženou konfiguraci do Texy instance.
     */
    public function setTexyConfig(
        Texy $texy,
        array $texyConfig
    ): void {
        if (
            !array_key_exists('allowedTags', $texyConfig)
            || (
                !is_bool($texyConfig['allowedTags'])
                && !is_array($texyConfig['allowedTags'])
            )
        ) {
            throw new InvalidArgumentException(
                'Neplatná konfigurace allowedTags.'
            );
        }

        if (
            isset($texyConfig['allowedSyntax'])
            && is_array($texyConfig['allowedSyntax'])
        ) {
            foreach ($texyConfig['allowedSyntax'] as $key => $value) {
                if (
                    is_string($key)
                    && is_bool($value)
                    && array_key_exists($key, $texy->allowedSyntax)
                ) {
                    $texy->allowedSyntax[$key] = $value;
                }
            }
        }

        $texy->htmlPolicy->allowedTags = $texyConfig['allowedTags'];
    }

    /**
     * Provede celý proces:
     * WordPress → překlad → Texy.
     */
    public function configure(Texy $texy): void
    {
        $wordpressConfig = $this->getWordPressConfig();

        $texyConfig = $this->translate($wordpressConfig);

        $this->setTexyConfig($texy, $texyConfig);
    }

    /**
     * Přeloží seznam povolených HTML značek a atributů.
     */
    private function translateAllowedTags(array $allowedHtml): array
    {
        $translated = [];

        // Globální atributy, které platí pro všechny značky.
        $globalAttributes = [];

        if (isset($allowedHtml['*'])) {
            $globalAttributes = $this->translateAttributes(
                $allowedHtml['*']
            );
        }

        if ($globalAttributes === true) {
            $translated['*'] = true;
        } elseif ($globalAttributes !== []) {
            $translated['*'] = $globalAttributes;
        }

        foreach ($allowedHtml as $tag => $attributes) {
            if (
                !is_string($tag)
                || $tag === '*'
                || !preg_match('/^[a-z][a-z0-9:-]*$/D', $tag)
            ) {
                continue;
            }

            $tagAttributes = $this->translateAttributes($attributes);

            if ($tagAttributes === true) {
                $translated[$tag] = true;
                continue;
            }

            $translated[$tag] = array_values(
                array_unique($tagAttributes)
            );
        }

        return $translated;
    }

    /**
     * Přeloží atributy jedné HTML značky.
     *
     * WordPress může u atributu definovat také konkrétní
     * povolené hodnoty. Ty Texy allowedTags neumí vyjádřit,
     * proto takové atributy nepovolujeme.
     *
     * @return array<int, string>|bool
     */
    private function translateAttributes(mixed $attributes): array|bool
    {
        if ($attributes === true) {
            return true;
        }

        if (!is_array($attributes)) {
            return [];
        }

        $translated = [];

        foreach ($attributes as $attribute => $allowed) {
            if (
                is_string($attribute)
                && preg_match('/^[a-z][a-z0-9:_-]*$/D', $attribute)
                && $allowed === true
            ) {
                $translated[] = $attribute;
            }
        }

        return $translated;
    }
}
