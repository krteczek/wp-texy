<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Zdrojové řetězce jsou anglicky, čeština je překlad v languages/.
 * Test hlídá, že .pot i české .po pokrývají všechny přeložitelné
 * řetězce z distribuovaného kódu a že .mo existuje a je platné.
 */
final class TranslationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
    }

    #[Test]
    public function czechTranslationCoversEverySourceString(): void
    {
        $sourceIds = $this->sourceMsgIds();
        self::assertNotSame([], $sourceIds);

        foreach (['languages/wp-texy.pot', 'languages/wp-texy-cs_CZ.po'] as $file) {
            $path = $this->root . '/' . $file;
            self::assertFileExists($path);
            $catalogue = (string) file_get_contents($path);

            foreach ($sourceIds as $msgid) {
                self::assertStringContainsString(
                    'msgid "' . str_replace('"', '\\"', $msgid) . '"',
                    $catalogue,
                    $file . ' neobsahuje řetězec: ' . $msgid,
                );
            }
        }
    }

    #[Test]
    public function czechCatalogueHasNoEmptyTranslation(): void
    {
        $po = (string) file_get_contents($this->root . '/languages/wp-texy-cs_CZ.po');

        // Hlavička (msgid "") má msgstr "" a metadata na dalších řádcích;
        // ostatní záznamy musí mít vyplněný překlad.
        $entries = preg_split('/\n\n/', $po) ?: [];
        foreach ($entries as $entry) {
            if (!str_contains($entry, 'msgid "') || str_contains($entry, 'msgid ""')) {
                continue;
            }

            self::assertDoesNotMatchRegularExpression(
                '/^msgstr(\[\d+\])? ""$/m',
                $entry,
                'Prázdný český překlad v záznamu: ' . $entry,
            );
        }
    }

    #[Test]
    public function compiledCzechCatalogueExists(): void
    {
        $path = $this->root . '/languages/wp-texy-cs_CZ.mo';
        self::assertFileExists($path);

        $mo = (string) file_get_contents($path);
        self::assertGreaterThan(28, strlen($mo));
        // Magické číslo MO formátu (little-endian).
        self::assertSame(0x950412DE, unpack('V', substr($mo, 0, 4))[1]);
        self::assertStringContainsString('Nastavení', $mo);
        self::assertStringContainsString('Zpracovat komentáře jako Texy', $mo);
    }

    /**
     * Všechny msgid z překladových funkcí v distribuovaném kódu.
     *
     * @return list<string>
     */
    private function sourceMsgIds(): array
    {
        $ids = [];
        $files = array_merge(
            glob($this->root . '/src/*.php') ?: [],
            glob($this->root . '/src/*/*.php') ?: [],
            [$this->root . '/texy.php'],
        );

        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            if (preg_match_all(
                "/(?:esc_html_x|esc_html__|__|_n)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/",
                $code,
                $matches,
            ) > 0) {
                foreach ($matches[1] as $msgid) {
                    $ids[str_replace("\\'", "'", $msgid)] = true;
                }
            }
        }

        return array_keys($ids);
    }
}
