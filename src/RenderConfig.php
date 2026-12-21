<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;

/**
 * Rendering configuration that is not security policy.
 *
 * This covers things that change appearance and text (headings, typography,
 * hyphenation). It is edited in the admin, so it is stored in the settings
 * and feeds into the cache fingerprint.
 */
final class RenderConfig
{
    public function __construct(
        public readonly int $headingTop = 2,
        public readonly bool $typography = true,
        public readonly bool $hyphenation = true,
    ) {
        if ($headingTop < 1 || $headingTop > 6) {
            throw new InvalidArgumentException('headingTop must be 1-6.');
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
