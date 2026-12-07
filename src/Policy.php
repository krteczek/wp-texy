<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;
use Texy\Texy;

/**
 * Neměnná bezpečnostní politika pro jednoho autora.
 *
 * Politika je čistá data: které Texy syntaxe smí autor použít, jaké HTML
 * smí zapsat přímo a jaká URL schémata se smí objevit ve výstupu.
 * Aplikuje se na instanci Texy až při renderu, takže stejný obsah se
 * vždy vykreslí stejně — bez ohledu na to, kdo se na něj dívá.
 *
 * Politiky jsou verzované. Změna jejich obsahu znamená novou verzi;
 * uložená verze u příspěvku se nikdy nepřepisuje na „aktuální" definici.
 */
final class Policy
{
    /** Verze formátu politiky. Změna = invalidace cache. */
    public const VERSION = 1;

    public const LINK_SCHEMES = '~https?:|mailto:~A';

    public const IMAGE_SCHEMES = '~https?:~A';

    /**
     * @param array<string, bool>                   $allowedSyntax Mapa syntaxe => povoleno; klíč '*' = všechny.
     * @param bool|array<string, bool|list<string>> $allowedTags  true = vše, false = nic, jinak tag => atributy.
     * @param bool|list<string>                     $allowedClasses
     * @param bool|list<string>                     $allowedStyles
     */
    public function __construct(
        public readonly string $id,
        public readonly array $allowedSyntax,
        public readonly bool|array $allowedTags,
        public readonly bool|array $allowedClasses = false,
        public readonly bool|array $allowedStyles = false,
        public readonly string $linkSchemes = self::LINK_SCHEMES,
        public readonly string $imageSchemes = self::IMAGE_SCHEMES,
        public readonly int $version = self::VERSION,
    ) {
    }

    /**
     * Aplikuje politiku na instanci Texy. Vše, co politika výslovně
     * nepovolí, zůstává zakázané (fail closed).
     */
    public function applyTo(Texy $texy): void
    {
        $syntax = $this->allowedSyntax;
        $allowAll = ($syntax['*'] ?? false) === true;
        unset($syntax['*']);

        $texy->allowedSyntax = array_fill_keys(array_keys($texy->allowedSyntax), $allowAll);

        foreach ($syntax as $name => $enabled) {
            if (!array_key_exists($name, $texy->allowedSyntax)) {
                throw new InvalidArgumentException(sprintf(
                    'Neznámá Texy syntaxe "%s" v politice "%s".',
                    $name,
                    $this->id,
                ));
            }

            $texy->allowedSyntax[$name] = $enabled;
        }

        $texy->htmlPolicy->allowedTags = $this->allowedTags;
        $texy->htmlPolicy->allowedClasses = $this->allowedClasses;
        $texy->htmlPolicy->allowedStyles = $this->allowedStyles;
        $texy->urlPolicy->linkPattern = $this->linkSchemes;
        $texy->urlPolicy->imagePattern = $this->imageSchemes;
    }

    /** Je syntaxe v této politice povolená? */
    public function syntaxEnabled(string $name): bool
    {
        if (($this->allowedSyntax['*'] ?? false) === true) {
            return ($this->allowedSyntax[$name] ?? true) === true;
        }

        return ($this->allowedSyntax[$name] ?? false) === true;
    }

    /**
     * Stabilní otisk politiky pro klíč cache. Nezávisí na pořadí klíčů.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode(
            self::normalized($this->toArray()),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'allowedSyntax' => $this->allowedSyntax,
            'allowedTags' => $this->allowedTags,
            'allowedClasses' => $this->allowedClasses,
            'allowedStyles' => $this->allowedStyles,
            'linkSchemes' => $this->linkSchemes,
            'imageSchemes' => $this->imageSchemes,
        ];
    }

    private static function normalized(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);

        foreach ($value as $key => $item) {
            $value[$key] = self::normalized($item);
        }

        if (!$isList) {
            ksort($value);
        }

        return $value;
    }
}
