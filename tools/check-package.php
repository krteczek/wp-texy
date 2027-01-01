<?php

declare(strict_types=1);

/**
 * Verifies the structure of the installable ZIP without extracting it into the repository.
 *
 * Translation catalogues are tracked only as .po; the .mo files inside the
 * ZIP are compiled during the build, so every .po must have its compiled
 * .mo beside it and no .mo may exist without a .po.
 */

$zipPath = $argv[1] ?? dirname(__DIR__) . '/build/wp-texy.zip';

/**
 * @param string $message
 */
function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

if (!is_file($zipPath)) {
    fail('ZIP does not exist: ' . $zipPath);
}

if (!class_exists(PharData::class)) {
    fail('The Phar PHP extension is not available.');
}

try {
    $zip = new PharData($zipPath);
} catch (Throwable $e) {
    fail('Cannot open ZIP: ' . $e->getMessage());
}

$required = [
    'wp-texy/texy.php',
    'wp-texy/uninstall.php',
    'wp-texy/src/functions.php',
    'wp-texy/vendor/autoload.php',
    'wp-texy/vendor/composer/installed.php',
    'wp-texy/vendor/texy/texy/src/Texy.php',
    'wp-texy/vendor/texy/texy/license.md',
    'wp-texy/vendor/texy/texy/composer.json',
    'wp-texy/languages/wp-texy.pot',
    'wp-texy/languages/wp-texy-cs_CZ.po',
    'wp-texy/languages/wp-texy-cs_CZ.mo',
    'wp-texy/readme.txt',
    'wp-texy/LICENSE',
    'wp-texy/CHANGELOG.md',
    'wp-texy/assets/icon.svg',
    'wp-texy/assets/banner.svg',
    'wp-texy/assets/icon-128x128.png',
    'wp-texy/assets/icon-256x256.png',
    'wp-texy/assets/banner-772x250.png',
    'wp-texy/assets/banner-1544x500.png',
];

$forbidden = [
    'wp-texy/tests/',
    'wp-texy/src/Spike/',
    'wp-texy/docs/',
    'wp-texy/phpunit',
    'wp-texy/phpstan',
    'wp-texy/vendor/bin/',
    'wp-texy/vendor/phpunit/',
    'wp-texy/vendor/phpstan/',
    'wp-texy/vendor/sebastian/',
    'wp-texy/vendor/phar-io/',
    'wp-texy/vendor/nikic/',
    'wp-texy/vendor/myclabs/',
    '/.git/',
];

foreach ($required as $entry) {
    if (!$zip->offsetExists($entry)) {
        fail('ZIP does not contain: ' . $entry);
    }
}

$real = realpath($zipPath);
$prefix = 'phar://' . str_replace('\\', '/', $real) . '/';
$count = 0;
$entries = [];

foreach (new RecursiveIteratorIterator($zip) as $file) {
    $path = str_replace('\\', '/', $file->getPathname());

    if (!str_starts_with($path, $prefix)) {
        fail('Unexpected path in ZIP: ' . $path);
    }

    $entry = substr($path, strlen($prefix));

    if ($entry === '' || str_starts_with($entry, '/') || str_contains($entry, '..')) {
        fail('Invalid path in ZIP: ' . $entry);
    }

    if (!str_starts_with($entry, 'wp-texy/')) {
        fail('Entry is not under wp-texy/: ' . $entry);
    }

    foreach ($forbidden as $needle) {
        if (str_contains('/' . $entry, $needle)) {
            fail('ZIP contains a forbidden entry: ' . $entry);
        }
    }

    $basename = strtolower(basename($entry));

    if ($basename === 'debug.php' || str_ends_with($basename, '.log')) {
        fail('ZIP contains a debug file: ' . $entry);
    }

    $entries[] = $entry;
    $count++;
}

if ($count === 0) {
    fail('ZIP is empty.');
}

foreach ($entries as $entry) {
    if (str_starts_with($entry, 'wp-texy/languages/') && str_ends_with($entry, '.po')) {
        $compiled = substr($entry, 0, -3) . '.mo';

        if (!in_array($compiled, $entries, true)) {
            fail('ZIP contains ' . $entry . ' without its compiled ' . $compiled . '.');
        }
    }

    if (str_starts_with($entry, 'wp-texy/languages/') && str_ends_with($entry, '.mo')) {
        $source = substr($entry, 0, -3) . '.po';

        if (!in_array($source, $entries, true)) {
            fail('ZIP contains ' . $entry . ' without its source ' . $source . '.');
        }

        $mo = $zip[$entry]->getContent();

        if (strlen($mo) <= 28 || unpack('V', substr($mo, 0, 4))[1] !== 0x950412DE) {
            fail('ZIP contains an invalid MO catalogue: ' . $entry);
        }
    }
}

$installed = $zip['wp-texy/vendor/composer/installed.php']->getContent();

if (str_contains($installed, "'dev_requirement' => true")) {
    fail('vendor/composer/installed.php contains a development dependency.');
}

$texyPosition = strpos($installed, "'texy/texy' => array(");

if ($texyPosition === false) {
    fail('vendor/composer/installed.php does not contain texy/texy.');
}

if (preg_match("/'pretty_version'\\s*=>\\s*'([^']+)'/", substr($installed, $texyPosition, 600), $texyVersionMatch) !== 1) {
    fail('Cannot determine the Texy version from installed.php.');
}

$texyVersion = ltrim($texyVersionMatch[1], 'v');

if ($texyVersion !== '4.0.1') {
    fail('ZIP contains an unexpected Texy version: ' . $texyVersion);
}

$texyLicense = $zip['wp-texy/vendor/texy/texy/license.md']->getContent();

if (!str_contains($texyLicense, 'New BSD License') || !str_contains($texyLicense, 'David Grudl')) {
    fail('Texy license.md does not contain the expected BSD license and author.');
}

$texyComposer = json_decode($zip['wp-texy/vendor/texy/texy/composer.json']->getContent(), true);

if (!is_array($texyComposer) || ($texyComposer['name'] ?? null) !== 'texy/texy') {
    fail('Texy composer.json does not have the expected name.');
}

$texyLicenses = $texyComposer['license'] ?? null;

if (!is_array($texyLicenses) || !in_array('BSD-3-Clause', $texyLicenses, true)) {
    fail('Texy composer.json does not state the BSD-3-Clause license.');
}

$texyAuthors = $texyComposer['authors'] ?? null;

if (!is_array($texyAuthors) || ($texyAuthors[0]['name'] ?? null) !== 'David Grudl') {
    fail('Texy composer.json does not state David Grudl as author.');
}

$readme = $zip['wp-texy/readme.txt']->getContent();

if (preg_match('/== Third-party software ==.*?Version:\s*4\.0\.1/s', $readme) !== 1) {
    fail('readme.txt does not contain a third-party section with the Texy version.');
}

$texy = $zip['wp-texy/texy.php']->getContent();

if (preg_match('/Version:\s*([0-9]+\.[0-9]+\.[0-9]+)/', $texy, $header) !== 1) {
    fail('texy.php does not have a valid Version header.');
}

if (preg_match("/WP_TEXY_VERSION', '([^']+)'/", $texy, $constant) !== 1) {
    fail('texy.php does not have a valid WP_TEXY_VERSION constant.');
}

if ($header[1] !== $constant[1]) {
    fail('The header version and WP_TEXY_VERSION differ.');
}

echo 'ZIP OK: ' . $count . ' entries, version ' . $header[1] . PHP_EOL;
