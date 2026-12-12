<?php

declare(strict_types=1);

/**
 * Ověří strukturu instalačního ZIPu bez jeho rozbalení do repozitáře.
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
    fail('ZIP neexistuje: ' . $zipPath);
}

if (!class_exists(PharData::class)) {
    fail('PHP rozšíření Phar není dostupné.');
}

try {
    $zip = new PharData($zipPath);
} catch (Throwable $e) {
    fail('ZIP nelze otevřít: ' . $e->getMessage());
}

$required = [
    'wp-texy/texy.php',
    'wp-texy/uninstall.php',
    'wp-texy/src/functions.php',
    'wp-texy/vendor/autoload.php',
    'wp-texy/vendor/composer/installed.php',
    'wp-texy/vendor/texy/texy/src/Texy.php',
    'wp-texy/readme.txt',
    'wp-texy/LICENSE',
    'wp-texy/CHANGELOG.md',
];

$forbidden = [
    'wp-texy/tests/',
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
        fail('ZIP neobsahuje: ' . $entry);
    }
}

$real = realpath($zipPath);
$prefix = 'phar://' . str_replace('\\', '/', $real) . '/';
$count = 0;

foreach (new RecursiveIteratorIterator($zip) as $file) {
    $path = str_replace('\\', '/', $file->getPathname());

    if (!str_starts_with($path, $prefix)) {
        fail('Neočekávaná cesta v ZIPu: ' . $path);
    }

    $entry = substr($path, strlen($prefix));

    if ($entry === '' || str_starts_with($entry, '/') || str_contains($entry, '..')) {
        fail('Neplatná cesta v ZIPu: ' . $entry);
    }

    if (!str_starts_with($entry, 'wp-texy/')) {
        fail('Položka není pod wp-texy/: ' . $entry);
    }

    foreach ($forbidden as $needle) {
        if (str_contains('/' . $entry, $needle)) {
            fail('ZIP obsahuje zakázanou položku: ' . $entry);
        }
    }

    $count++;
}

if ($count === 0) {
    fail('ZIP je prázdný.');
}

$installed = $zip['wp-texy/vendor/composer/installed.php']->getContent();

if (str_contains($installed, "'dev_requirement' => true")) {
    fail('vendor/composer/installed.php obsahuje vývojovou závislost.');
}

$texy = $zip['wp-texy/texy.php']->getContent();

if (preg_match('/Version:\s*([0-9]+\.[0-9]+\.[0-9]+)/', $texy, $header) !== 1) {
    fail('texy.php nemá platnou hlavičku Version.');
}

if (preg_match("/WP_TEXY_VERSION', '([^']+)'/", $texy, $constant) !== 1) {
    fail('texy.php nemá platnou konstantu WP_TEXY_VERSION.');
}

if ($header[1] !== $constant[1]) {
    fail('Verze v hlavičce a WP_TEXY_VERSION se liší.');
}

echo 'ZIP OK: ' . $count . ' položek, verze ' . $header[1] . PHP_EOL;
