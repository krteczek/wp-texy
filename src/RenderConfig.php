<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;

/**
 * Konfigurace renderu, která není bezpečnostní politikou.
 *
 * Patří sem věci, které mění vzhled a text (nadpisy, typografie, dělení slov).
 * Mění se v administraci, proto se ukládá do nastavení a vstupuje do otisku cache.
 */
final class RenderConfig
{
    public function __construct(
        public readonly int $headingTop = 2,
        public readonly bool $typography = true,
        public readonly bool $hyphenation = true,
    ) {
        if ($headingTop < 1 || $headingTop > 6) {
            throw new InvalidArgumentException('headingTop musí být 1–6.');
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        return new self(
            headingTop: isset($values['heading_top']) && is_int($values['heading_top'])
                ? $values['heading_top']
                : 2,
            typography: !isset($values['typography']) || $values['typography'] !== false,
            hyphenation: !isset($values['hyphenation']) || $values['hyphenation'] !== false,
        );
    }

    public function fingerprint(): string
    {
        return hash('sha256', implode('|', [
            'h' . $this->headingTop,
            't' . ($this->typography ? '1' : '0'),
            'y' . ($this->hyphenation ? '1' : '0'),
        ]));
    }
}
