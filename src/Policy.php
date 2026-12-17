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
    public const VERSION = 2;

    public const LINK_SCHEMES = '~https?:|mailto:~A';

    public const IMAGE_SCHEMES = '~https?:~A';

    /** @var list<string>|null */
    private static ?array $builtinSyntaxes = null;

    /**
     * Vestavěné syntaxe Texy; wildcard `*` kryje jen tyto.
     *
     * @return list<string>
     */
    private static function builtinSyntaxes(): array
    {
        if (self::$builtinSyntaxes === null) {
            self::$builtinSyntaxes = array_keys((new Texy())->allowedSyntax);
        }

        return self::$builtinSyntaxes;
    }

    /**
     * @param array<string, bool>                   $allowedSyntax Mapa syntaxe => povoleno; klíč '*' = všechny.
     * @param bool|array<string, bool|list<string>> $allowedTags  true = vše, false = nic, jinak tag => atributy.
     * @param bool|list<string>                     $allowedClasses
     * @param bool|list<string>                     $allowedStyles
     * @param bool                                  $linkNoFollow  Odkazy dostanou rel="nofollow". Vypíná se jen
     *                                                             u důvěryhodného autora.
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
        public readonly bool $linkNoFollow = true,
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

        $builtin = array_flip(self::builtinSyntaxes());
        $allowed = [];

        foreach (array_keys($texy->allowedSyntax) as $name) {
            // Wildcard povoluje jen vestavěné syntaxe; vlastní musí být
            // výslovně v mapě politiky (typicky přes wp_texy_grants).
            $allowed[$name] = $allowAll && isset($builtin[$name]);
        }

        $texy->allowedSyntax = $allowed;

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
        $texy->htmlOutput->linkNoFollow = $this->linkNoFollow;
    }

    /**
     * Stejná politika, ale s pravidly pro odkazy z jiné politiky.
     *
     * Schémata URL a nofollow jsou bezpečnostní nastavení výstupu, ne
     * vlastnost obsahu: z uloženého snapshotu se nikdy nepřebírají, platí
     * vždy aktuální definice.
     */
    public function withLinkPolicyOf(self $other): self
    {
        return new self(
            $this->id,
            $this->allowedSyntax,
            $this->allowedTags,
            $this->allowedClasses,
            $this->allowedStyles,
            $other->linkSchemes,
            $other->imageSchemes,
            $this->version,
            $other->linkNoFollow,
        );
    }

    /**
     * Je syntaxe v této politice povolená? Wildcard kryje jen vestavěné.
     *
     * @param list<string>|null $builtinSyntaxes
     */
    public function syntaxEnabled(string $name, ?array $builtinSyntaxes = null): bool
    {
        $builtinSyntaxes ??= self::builtinSyntaxes();

        if (($this->allowedSyntax['*'] ?? false) === true) {
            if (!in_array($name, $builtinSyntaxes, true)) {
                return $this->explicitlyEnabled($name);
            }

            return ($this->allowedSyntax[$name] ?? true) === true;
        }

        return ($this->allowedSyntax[$name] ?? false) === true;
    }

    /**
     * Je syntaxe výslovně uvedená v mapě politiky?
     *
     * Wildcard `*` se zde nepočítá; slouží k povolení vlastních syntaxí
     * jen tehdy, když je rozšíření skutečně zapíše do grantů.
     */
    public function explicitlyEnabled(string $name): bool
    {
        return ($this->allowedSyntax[$name] ?? false) === true;
    }

    /**
     * Je tato politika stejně nebo více omezující než $other?
     *
     * Slouží k validaci filtru `wp_texy_policy` a uložených snapshotů:
     * smí politiku jen zúžit, nikdy rozšířit. URL vzory musí zůstat stejné,
     * protože jejich vzájemnou šíři nelze spolehlivě porovnat. Odkazy bez
     * nofollow nejsou omezující než odkazy s nofollow.
     *
     * @param list<string>|null $builtinSyntaxes Vestavěné syntaxe Texy; wildcard
     *        `*` je smí pokrýt, vlastní syntaxe musí být v $other výslovně.
     */
    public function isSubsetOf(self $other, ?array $builtinSyntaxes = null): bool
    {
        $builtinSyntaxes ??= self::builtinSyntaxes();
        $builtin = array_flip($builtinSyntaxes);

        foreach ($this->allowedSyntax as $name => $enabled) {
            if ($enabled !== true) {
                continue;
            }

            if ($name === '*') {
                if (($other->allowedSyntax['*'] ?? false) !== true) {
                    return false;
                }

                // Wildcard nesmí znovu zapnout syntaxi, kterou other explicitně vypíná.
                foreach ($other->allowedSyntax as $otherName => $otherEnabled) {
                    if ($otherName !== '*' && $otherEnabled === false && $this->syntaxEnabled($otherName)) {
                        return false;
                    }
                }

                continue;
            }

            if (isset($builtin[$name])) {
                if (!$other->syntaxEnabled($name)) {
                    return false;
                }
            } elseif (!$other->explicitlyEnabled($name)) {
                // Vlastní syntaxe nesmí projít jen přes wildcard.
                return false;
            }
        }

        if (!$this->tagsAreSubsetOf($other)) {
            return false;
        }

        if (!$this->listIsSubsetOf($this->allowedClasses, $other->allowedClasses)) {
            return false;
        }

        if (!$this->listIsSubsetOf($this->allowedStyles, $other->allowedStyles)) {
            return false;
        }

        if (!$this->linkNoFollow && $other->linkNoFollow) {
            return false;
        }

        return $this->linkSchemes === $other->linkSchemes
            && $this->imageSchemes === $other->imageSchemes;
    }

    private function tagsAreSubsetOf(self $other): bool
    {
        if ($this->allowedTags === false || $this->allowedTags === []) {
            return true;
        }

        if ($other->allowedTags === true) {
            return true;
        }

        if ($this->allowedTags === true || !is_array($other->allowedTags)) {
            return false;
        }

        foreach ($this->allowedTags as $tag => $attributes) {
            if ($attributes === false) {
                continue;
            }

            if (!array_key_exists($tag, $other->allowedTags)) {
                return false;
            }

            $otherAttributes = $other->allowedTags[$tag];

            if ($attributes === true) {
                if ($otherAttributes !== true) {
                    return false;
                }

                continue;
            }

            if ($otherAttributes === true) {
                continue;
            }

            if (!is_array($attributes) || !is_array($otherAttributes)) {
                return false;
            }

            foreach ($attributes as $attribute) {
                if (!is_string($attribute) || !in_array($attribute, $otherAttributes, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param bool|list<string> $candidate
     * @param bool|list<string> $base
     */
    private function listIsSubsetOf(bool|array $candidate, bool|array $base): bool
    {
        if ($candidate === false || $candidate === []) {
            return true;
        }

        if ($base === true) {
            return true;
        }

        if ($candidate === true || !is_array($base)) {
            return false;
        }

        foreach ($candidate as $value) {
            if (!is_string($value) || !in_array($value, $base, true)) {
                return false;
            }
        }

        return true;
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
            'linkNoFollow' => $this->linkNoFollow,
        ];
    }

    /**
     * Sestaví politiku z uloženého snapshotu.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;

        if (!is_string($id) || $id === '') {
            throw new InvalidArgumentException('Politika nemá platné id.');
        }

        $syntax = $data['allowedSyntax'] ?? null;

        if (!is_array($syntax)) {
            throw new InvalidArgumentException('Politika nemá platnou mapu syntaxí.');
        }

        $allowedSyntax = [];

        foreach ($syntax as $name => $enabled) {
            if (!is_string($name) || !is_bool($enabled)) {
                throw new InvalidArgumentException('Mapa syntaxí musí být syntaxe => bool.');
            }

            $allowedSyntax[$name] = $enabled;
        }

        $allowedTags = $data['allowedTags'] ?? null;

        if (!is_bool($allowedTags) && !is_array($allowedTags)) {
            throw new InvalidArgumentException('Politika nemá platná allowedTags.');
        }

        return new self(
            $id,
            $allowedSyntax,
            $allowedTags,
            self::tagsValue($data['allowedClasses'] ?? false),
            self::tagsValue($data['allowedStyles'] ?? false),
            is_string($data['linkSchemes'] ?? null) ? $data['linkSchemes'] : self::LINK_SCHEMES,
            is_string($data['imageSchemes'] ?? null) ? $data['imageSchemes'] : self::IMAGE_SCHEMES,
            is_int($data['version'] ?? null) ? $data['version'] : self::VERSION,
            // Fail closed: nofollow se vypne jen výslovným false.
            ($data['linkNoFollow'] ?? true) !== false,
        );
    }

    /**
     * @return bool|list<string>
     */
    private static function tagsValue(mixed $value): bool|array
    {
        if (is_bool($value)) {
            return $value;
        }

        if (!is_array($value)) {
            return false;
        }

        return array_values(array_filter($value, 'is_string'));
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
