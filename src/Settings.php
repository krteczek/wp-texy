<?php

declare(strict_types=1);

namespace WpTexy;

use InvalidArgumentException;

/**
 * Plugin settings.
 *
 * Default values live in code; the database holds only deviations. A new
 * plugin version therefore takes effect without migration, and stored
 * settings cannot be "broken".
 */
final class Settings
{
    public const OPTION = 'wp_texy_settings';

    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'post_types' => ['post', 'page'],
        // Comments are visitor content: opt-in, off by default.
        'comments' => false,
        'terms' => true,
        'heading_top' => 2,
        'typography' => true,
        'hyphenation' => true,
        'excerpt_words' => 55,
    ];

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];

        $values = self::DEFAULTS;

        foreach ($stored as $key => $value) {
            if (array_key_exists($key, self::DEFAULTS)) {
                $values[$key] = $value;
            }
        }

        return $this->sanitize($values);
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @return list<string>
     */
    public function postTypes(): array
    {
        $types = $this->all()['post_types'] ?? self::DEFAULTS['post_types'];

        return is_array($types) ? array_values(array_filter($types, 'is_string')) : [];
    }

    public function renderConfig(): RenderConfig
    {
        return RenderConfig::fromArray($this->all());
    }

    /**
     * Stores only deviations from the default values.
     *
     * @param array<string, mixed> $values
     */
    public function update(array $values): void
    {
        $sanitized = $this->sanitize($values + $this->all());
        $diff = [];

        foreach ($sanitized as $key => $value) {
            if ($value !== self::DEFAULTS[$key]) {
                $diff[$key] = $value;
            }
        }

        update_option(self::OPTION, $diff, false);
    }

    public function reset(): void
    {
        delete_option(self::OPTION);
    }

    public function export(): string
    {
        return (string) wp_json_encode($this->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function import(string $json): void
    {
        $decoded = json_decode($json, true);

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Import is not a valid JSON object.');
        }

        $this->update($decoded);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function sanitize(array $values): array
    {
        $types = $values['post_types'] ?? self::DEFAULTS['post_types'];
        $types = is_array($types) ? $types : [];
        $types = array_values(array_filter(
            $types,
            static fn (mixed $type): bool => is_string($type) && preg_match('/^[a-z0-9_-]+$/D', $type) === 1,
        ));

        $headingTop = $values['heading_top'] ?? self::DEFAULTS['heading_top'];
        $headingTop = is_int($headingTop) ? $headingTop : (int) $headingTop;
        $headingTop = max(1, min(6, $headingTop));

        $excerptWords = $values['excerpt_words'] ?? self::DEFAULTS['excerpt_words'];
        $excerptWords = is_int($excerptWords) ? $excerptWords : (int) $excerptWords;
        $excerptWords = max(1, min(200, $excerptWords));

        return [
            'post_types' => $types === [] ? self::DEFAULTS['post_types'] : $types,
            'comments' => self::toBool($values['comments'] ?? false, false),
            'terms' => self::toBool($values['terms'] ?? true, true),
            'heading_top' => $headingTop,
            'typography' => self::toBool($values['typography'] ?? true, true),
            'hyphenation' => self::toBool($values['hyphenation'] ?? true, true),
            'excerpt_words' => $excerptWords,
        ];
    }

    /**
     * Normalizes booleans, including from JSON import (`0`, `"false"`, `"off"`…).
     */
    private static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'no', 'off'], true);
        }

        return $default;
    }
}
