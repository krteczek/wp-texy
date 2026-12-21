<?php

declare(strict_types=1);

/**
 * Minimal deterministic PO to MO compiler.
 *
 * The repository tracks only the .po catalogues; the binary .mo files are
 * compiled during the ZIP build (tools/build-zip.php), so no msgfmt or
 * WP-CLI is needed and the same .po always yields the same .mo bytes.
 *
 * Supported PO features: header entry, msgctxt, msgid_plural with
 * msgstr[n] forms, multiline strings and C-style escapes. Fuzzy and
 * untranslated entries are skipped, obsolete (#~) entries are ignored,
 * exactly like msgfmt without --use-fuzzy. Anything malformed throws.
 */

/**
 * Compiles PO catalogue contents to MO binary contents.
 *
 * @throws RuntimeException On malformed input.
 */
function compilePoToMo(string $po, string $sourceName = 'catalogue.po'): string
{
    $entries = parsePoCatalogue($po, $sourceName);

    // MO originals are sorted bytewise; plural originals carry the plural
    // msgid after a NUL, contexts are joined with EOT (0x04), matching
    // gettext. No hash table is written (readers do not need one), which
    // keeps the output a pure function of the catalogue.
    $originals = [];
    $translations = [];

    foreach ($entries as $entry) {
        $original = $entry['msgid'];

        if ($entry['msgctxt'] !== null) {
            $original = $entry['msgctxt'] . "\x04" . $original;
        }

        if ($entry['msgid_plural'] !== null) {
            $original .= "\0" . $entry['msgid_plural'];
        }

        if (isset($originals[$original])) {
            throw new RuntimeException($sourceName . ': duplicate entry for msgid "' . $entry['msgid'] . '".');
        }

        $originals[$original] = true;
        $translations[$original] = implode("\0", $entry['msgstr']);
    }

    $keys = array_keys($translations);
    usort($keys, 'strcmp');

    $count = count($keys);
    $originalTableOffset = 28;
    $translationTableOffset = $originalTableOffset + 8 * $count;
    $stringsOffset = $translationTableOffset + 8 * $count;

    $originalTable = '';
    $translationTable = '';
    $strings = '';
    $offset = $stringsOffset;

    foreach ($keys as $key) {
        $originalTable .= pack('VV', strlen($key), $offset);
        $strings .= $key . "\0";
        $offset += strlen($key) + 1;
    }

    foreach ($keys as $key) {
        $translation = $translations[$key];
        $translationTable .= pack('VV', strlen($translation), $offset);
        $strings .= $translation . "\0";
        $offset += strlen($translation) + 1;
    }

    $header = pack(
        'VVVVVVV',
        0x950412DE, // MO magic, little-endian
        0,          // revision
        $count,
        $originalTableOffset,
        $translationTableOffset,
        0,          // hash table size
        0,          // hash table offset
    );

    return $header . $originalTable . $translationTable . $strings;
}

/**
 * Parses a PO catalogue into translated entries.
 *
 * @return list<array{msgctxt: ?string, msgid: string, msgid_plural: ?string, msgstr: list<string>}>
 * @throws RuntimeException On malformed input.
 */
function parsePoCatalogue(string $po, string $sourceName): array
{
    $entries = [];
    $current = null;
    $field = null;      // 'msgctxt'|'msgid'|'msgid_plural'|'msgstr'|int (plural index)
    // Flags from comment lines belong to the next entry created.
    $pendingFuzzy = false;
    $pendingObsolete = false;

    $flush = static function (bool $keepPending = false) use (&$entries, &$current, &$pendingFuzzy, &$pendingObsolete, $sourceName): void {
        if ($current !== null) {
            if ($current['msgid'] === null) {
                throw new RuntimeException($sourceName . ': entry without msgid.');
            }

            $isHeader = $current['msgid'] === '' && $current['msgctxt'] === null;
            $translated = $current['msgstr'] !== []
                && !in_array('', $current['msgstr'], true);

            // msgfmt drops fuzzy and untranslated entries; the header
            // entry is always kept.
            if (!$current['obsolete'] && ($isHeader || (!$current['fuzzy'] && $translated))) {
                if ($current['msgstr'] === []) {
                    throw new RuntimeException($sourceName . ': header entry without msgstr.');
                }

                $entries[] = [
                    'msgctxt' => $current['msgctxt'],
                    'msgid' => $current['msgid'],
                    'msgid_plural' => $current['msgid_plural'],
                    'msgstr' => array_values($current['msgstr']),
                ];
            }
        }

        $current = null;

        if (!$keepPending) {
            $pendingFuzzy = false;
            $pendingObsolete = false;
        }
    };

    $lines = preg_split('/\r\n|\r|\n/', $po) ?: [];

    foreach ($lines as $index => $rawLine) {
        $lineNumber = $index + 1;
        $line = trim($rawLine);

        if ($line === '') {
            $flush();
            $field = null;
            continue;
        }

        if (str_starts_with($line, '#~')) {
            // Obsolete entry: kept out of the compiled catalogue.
            $pendingObsolete = true;

            if ($current !== null) {
                $current['obsolete'] = true;
            }
            $line = trim(substr($line, 2));

            if ($line === '') {
                continue;
            }
        } elseif (str_starts_with($line, '#')) {
            if (str_starts_with($line, '#,') && preg_match('/\bfuzzy\b/', $line) === 1) {
                $pendingFuzzy = true;
            }

            continue;
        }

        if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d+)\])?\s+"(.*)"$/s', $line, $match) === 1) {
            $keyword = $match[1];
            $value = unescapePoString($match[3], $sourceName, $lineNumber);

            // A new entry starts at msgctxt, or at msgid when the previous
            // entry already has one. Entries are normally separated by a
            // blank line, but do not rely on it.
            if (($keyword === 'msgctxt' || $keyword === 'msgid')
                && $current !== null
                && $current['msgid'] !== null
            ) {
                $flush(true);
            }

            if ($current === null) {
                $current = [
                    'msgctxt' => null,
                    'msgid' => null,
                    'msgid_plural' => null,
                    'msgstr' => [],
                    'fuzzy' => $pendingFuzzy,
                    'obsolete' => $pendingObsolete,
                ];
                $pendingFuzzy = false;
                $pendingObsolete = false;
            }

            if ($keyword === 'msgstr') {
                $pluralIndex = ($match[2] ?? '') === '' ? 0 : (int) $match[2];
                $current['msgstr'][$pluralIndex] = $value;
                $field = $pluralIndex;
            } else {
                if ($current[$keyword] !== null) {
                    throw new RuntimeException($sourceName . ':' . $lineNumber . ': duplicate ' . $keyword . ' in one entry.');
                }

                $current[$keyword] = $value;
                $field = $keyword;
            }

            continue;
        }

        if (preg_match('/^"(.*)"$/s', $line, $match) === 1) {
            if ($current === null || $field === null) {
                throw new RuntimeException($sourceName . ':' . $lineNumber . ': string continuation without a preceding keyword.');
            }

            $value = unescapePoString($match[1], $sourceName, $lineNumber);

            if (is_int($field)) {
                $current['msgstr'][$field] .= $value;
            } else {
                $current[$field] .= $value;
            }

            continue;
        }

        throw new RuntimeException($sourceName . ':' . $lineNumber . ': cannot parse line: ' . $line);
    }

    $flush();

    if ($entries === [] || $entries[0]['msgid'] !== '') {
        // The header carries charset and Plural-Forms; without it the
        // catalogue would silently misbehave at runtime.
        $hasHeader = false;

        foreach ($entries as $entry) {
            if ($entry['msgid'] === '' && $entry['msgctxt'] === null) {
                $hasHeader = true;
                break;
            }
        }

        if (!$hasHeader) {
            throw new RuntimeException($sourceName . ': missing header entry (msgid "").');
        }
    }

    return $entries;
}

/**
 * Decodes the contents of a quoted PO string (C-style escapes).
 *
 * @throws RuntimeException On an unknown escape.
 */
function unescapePoString(string $value, string $sourceName, int $lineNumber): string
{
    $result = '';
    $length = strlen($value);

    for ($i = 0; $i < $length; $i++) {
        $char = $value[$i];

        if ($char !== '\\') {
            $result .= $char;
            continue;
        }

        $i++;

        if ($i >= $length) {
            throw new RuntimeException($sourceName . ':' . $lineNumber . ': trailing backslash in string.');
        }

        $escaped = $value[$i];
        $result .= match ($escaped) {
            'n' => "\n",
            't' => "\t",
            'r' => "\r",
            'a' => "\a",
            'b' => "\b",
            'f' => "\f",
            'v' => "\v",
            '\\' => '\\',
            '"' => '"',
            "'" => "'",
            default => throw new RuntimeException(
                $sourceName . ':' . $lineNumber . ': unknown escape \\' . $escaped . ' in string.',
            ),
        };
    }

    return $result;
}

// Direct CLI use: php tools/compile-mo.php input.po output.mo
if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $input = $_SERVER['argv'][1] ?? null;
    $output = $_SERVER['argv'][2] ?? null;

    if (!is_string($input) || !is_string($output)) {
        fwrite(STDERR, 'Usage: php tools/compile-mo.php input.po output.mo' . PHP_EOL);
        exit(1);
    }

    $po = file_get_contents($input);

    if ($po === false) {
        fwrite(STDERR, 'Cannot read ' . $input . PHP_EOL);
        exit(1);
    }

    try {
        $mo = compilePoToMo($po, basename($input));
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(1);
    }

    if (file_put_contents($output, $mo) === false) {
        fwrite(STDERR, 'Cannot write ' . $output . PHP_EOL);
        exit(1);
    }

    echo 'Compiled: ' . $output . ' (' . strlen($mo) . ' B)' . PHP_EOL;
}
