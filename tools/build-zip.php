<?php

declare(strict_types=1);

/**
 * Sestaví instalační ZIP z aktuálního vendor/ (musí být nainstalovaný
 * s `composer install --no-dev --optimize-autoloader`).
 */

$root = dirname(__DIR__);
$buildDir = $root . '/build';
$stageDir = $buildDir . '/wp-texy';
$zipPath = $buildDir . '/wp-texy.zip';

/**
 * @param string $message
 */
function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($path);
}

/**
 * @param list<string> $excludeTopLevel
 */
function copyTree(string $source, string $target, array $excludeTopLevel = []): void
{
    $source = rtrim($source, '/\\');
    $target = rtrim($target, '/\\');

    if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
        fail('Nelze vytvořit adresář ' . $target);
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $item) {
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));

        if (in_array(explode('/', $relative)[0], $excludeTopLevel, true)) {
            continue;
        }

        $destination = $target . '/' . $relative;

        if ($item->isDir()) {
            if (!is_dir($destination) && !mkdir($destination, 0777, true) && !is_dir($destination)) {
                fail('Nelze vytvořit adresář ' . $destination);
            }

            continue;
        }

        if (!copy($item->getPathname(), $destination)) {
            fail('Nelze zkopírovat ' . $item->getPathname());
        }
    }
}

if (!is_file($root . '/vendor/autoload.php')) {
    fail('Chybí vendor/autoload.php. Spusť composer install --no-dev --optimize-autoloader.');
}

if (is_dir($root . '/vendor/phpunit') || is_dir($root . '/vendor/phpstan')) {
    fail('vendor/ obsahuje vývojové závislosti. Spusť composer install --no-dev --optimize-autoloader.');
}

if (!class_exists(PharData::class)) {
    fail('PHP rozšíření Phar není dostupné.');
}

removeTree($buildDir);

if (!mkdir($stageDir, 0777, true) && !is_dir($stageDir)) {
    fail('Nelze vytvořit ' . $stageDir);
}

foreach (['texy.php', 'uninstall.php', 'index.php', 'readme.txt', 'LICENSE', 'CHANGELOG.md'] as $file) {
    if (!copy($root . '/' . $file, $stageDir . '/' . $file)) {
        fail('Nelze zkopírovat ' . $file);
    }
}

foreach (['src', 'languages', 'vendor'] as $directory) {
    copyTree(
        $root . '/' . $directory,
        $stageDir . '/' . $directory,
        $directory === 'vendor' ? ['bin'] : [],
    );
}

if (!is_file($stageDir . '/vendor/autoload.php')) {
    fail('Staging neobsahuje vendor/autoload.php.');
}

$zip = new PharData($zipPath, 0, null, Phar::ZIP);

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST,
);

foreach ($iterator as $item) {
    if ($item->isDir()) {
        continue;
    }

    $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($buildDir) + 1));

    try {
        $zip->addFile($item->getPathname(), $relative);
    } catch (Throwable $e) {
        fail('Nelze přidat do ZIP: ' . $relative . ' (' . $e->getMessage() . ')');
    }
}

unset($zip);

$verify = new PharData($zipPath);

foreach (['wp-texy/vendor/autoload.php', 'wp-texy/texy.php', 'wp-texy/uninstall.php'] as $required) {
    if (!$verify->offsetExists($required)) {
        fail('ZIP neobsahuje ' . $required);
    }
}

unset($verify);

echo 'Vytvořeno: ' . $zipPath . PHP_EOL;
echo 'Velikost: ' . number_format((int) filesize($zipPath)) . " B\n";
