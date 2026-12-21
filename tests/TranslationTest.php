<?php

declare(strict_types=1);

namespace WpTexy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Zdrojové řetězce jsou anglicky, čeština je překlad v languages/.
 * Test hlídá, že .pot i české .po pokrývají všechny přeložitelné
 * řetězce z distribuovaného kódu. Binární .mo se netrackuje, kompiluje
 * ho až build ZIPu z .po (tools/compile-mo.php), takže test ověřuje
 * kompilátor a obsah zkompilovaného katalogu.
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
    public function czechCatalogueCompilesToValidMo(): void
    {
        $po = (string) file_get_contents($this->root . '/languages/wp-texy-cs_CZ.po');
        $mo = $this->compile($po);

        // Deterministický výstup: stejné .po, stejné bajty.
        self::assertSame($mo, $this->compile($po));

        $catalogue = $this->decodeMo($mo);

        // Hlavička nese charset a pravidlo plurálů.
        self::assertStringContainsString('Plural-Forms: nplurals=3;', $catalogue['']);
        self::assertSame('Nastavení', $catalogue['Settings']);
        self::assertSame('Zpracovat komentáře jako Texy', $catalogue['Process comments as Texy']);

        // Kontexty: stejné msgid, jiný překlad podle msgctxt.
        self::assertSame('Import', $catalogue["heading\x04Import"]);
        self::assertSame('Importovat', $catalogue["button\x04Import"]);

        // Plurály: originál i překlad nesou všechny tvary oddělené NUL.
        $plural = $catalogue["Cache rebuilt for %d post.\0Cache rebuilt for %d posts."];
        self::assertSame(
            [
                'Cache přebudována pro %d příspěvek.',
                'Cache přebudována pro %d příspěvky.',
                'Cache přebudována pro %d příspěvků.',
            ],
            explode("\0", $plural),
        );
    }

    #[Test]
    public function compilerSkipsFuzzyUntranslatedAndObsoleteEntries(): void
    {
        $po = <<<'PO'
            msgid ""
            msgstr "Content-Type: text/plain; charset=UTF-8\n"

            msgid "Kept"
            msgstr "Zachováno \"citace\"\n"
              "druhý řádek"

            #, fuzzy
            msgid "Fuzzy"
            msgstr "Rozmazané"

            msgid "Untranslated"
            msgstr ""

            #~ msgid "Obsolete"
            #~ msgstr "Zastaralé"
            PO;

        $catalogue = $this->decodeMo($this->compile($po));

        self::assertSame("Zachováno \"citace\"\ndruhý řádek", $catalogue['Kept']);
        self::assertArrayNotHasKey('Fuzzy', $catalogue);
        self::assertArrayNotHasKey('Untranslated', $catalogue);
        self::assertArrayNotHasKey('Obsolete', $catalogue);
    }

    private function compile(string $po): string
    {
        require_once $this->root . '/tools/compile-mo.php';

        return compilePoToMo($po, 'wp-texy-cs_CZ.po');
    }

    /**
     * Rozbalí MO na mapu originál => překlad.
     *
     * @return array<string, string>
     */
    private function decodeMo(string $mo): array
    {
        self::assertGreaterThan(28, strlen($mo));
        // Magické číslo MO formátu (little-endian).
        self::assertSame(0x950412DE, unpack('V', substr($mo, 0, 4))[1]);

        $header = unpack('Vrevision/Vcount/Voriginals/Vtranslations', substr($mo, 4, 16));
        self::assertIsArray($header);

        $catalogue = [];

        for ($i = 0; $i < $header['count']; $i++) {
            $original = unpack('Vlength/Voffset', substr($mo, $header['originals'] + 8 * $i, 8));
            $translation = unpack('Vlength/Voffset', substr($mo, $header['translations'] + 8 * $i, 8));
            self::assertIsArray($original);
            self::assertIsArray($translation);

            $catalogue[substr($mo, $original['offset'], $original['length'])]
                = substr($mo, $translation['offset'], $translation['length']);
        }

        return $catalogue;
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
