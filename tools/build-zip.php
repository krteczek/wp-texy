<?php

declare(strict_types=1);

/**
 * Builds the installable ZIP from the production vendor/.
 *
 * Before anything is written, the script validates all required inputs and
 * that the vendor tree contains no development requirements. The archive is
 * built in a temporary directory and replaces the previous ZIP only after a
 * successful verification.
 *
 * Translation catalogues are tracked only as .po; the binary .mo files are
 * compiled here from them (tools/compile-mo.php) and exist only inside the
 * ZIP, never in the repository.
 */

require __DIR__ . '/compile-mo.php';

$root = dirname(__DIR__);
$buildDir = $root . '/build';
$zipPath = $buildDir . '/wp-texy.zip';
$tempDir = null;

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
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($path);
}

/**
 * @param list<string> $excludeTopLevel
 */
function copyTree(string $source, string $target, array $excludeTopLevel = []): void
{
    $source = rtrim($source, '/\\');
    $target = rtrim($target, '/\\');

    if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
        fail('Cannot create directory ' . $target);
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
                fail('Cannot create directory ' . $destination);
            }

            continue;
        }

        if (!copy($item->getPathname(), $destination)) {
            fail('Cannot copy ' . $item->getPathname());
        }
    }
}

/**
 * Temporary debug files must not slip into the production archive.
 *
 * @param array<string, string> $files Map of archive path => source path.
 */
function validateArchiveFiles(array $files): void
{
    foreach (array_keys($files) as $name) {
        $basename = strtolower(basename(str_replace('\\', '/', $name)));

        if ($basename === 'debug.php' || str_ends_with($basename, '.log')) {
            fail('ZIP would contain a debug file: ' . $name);
        }
    }
}

/**
 * @param array<string, string> $files Map of archive path => source path.
 */
function writeDeterministicZip(string $path, array $files): void
{
    ksort($files, SORT_STRING);

    $body = '';
    $central = '';
    $offset = 0;
    $dosDate = 0x21; // 1980-01-01
    $dosTime = 0;

    foreach ($files as $name => $source) {
        $data = file_get_contents($source);

        if ($data === false) {
            fail('Cannot read ' . $source);
        }

        $crc = crc32($data);
        $size = strlen($data);
        $nameLength = strlen($name);

        $local = pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            0,
            0,
            $dosTime,
            $dosDate,
            $crc,
            $size,
            $size,
            $nameLength,
            0,
        ) . $name . $data;

        $central .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0,
            0,
            $dosTime,
            $dosDate,
            $crc,
            $size,
            $size,
            $nameLength,
            0,
            0,
            0,
            0,
            0,
            $offset,
        ) . $name;

        $body .= $local;
        $offset += strlen($local);
    }

    $centralOffset = $offset;
    $body .= $central;
    $body .= pack(
        'VvvvvVVv',
        0x06054b50,
        0,
        0,
        count($files),
        count($files),
        strlen($central),
        $centralOffset,
        0,
    );

    if (file_put_contents($path, $body) === false) {
        fail('Cannot write ' . $path);
    }
}

function validateInputs(string $root): void
{
    $files = [
        'texy.php',
        'uninstall.php',
        'index.php',
        'readme.txt',
        'LICENSE',
        'CHANGELOG.md',
        'vendor/autoload.php',
        'vendor/texy/texy/src/Texy.php',
        'vendor/texy/texy/license.md',
        'vendor/texy/texy/composer.json',
    ];

    foreach ($files as $file) {
        if (!is_file($root . '/' . $file)) {
            fail('Missing required file: ' . $file);
        }
    }

    foreach (['src', 'languages', 'vendor', 'assets'] as $directory) {
        if (!is_dir($root . '/' . $directory)) {
            fail('Missing required directory: ' . $directory);
        }
    }

    $installedFile = $root . '/vendor/composer/installed.php';

    if (!is_file($installedFile)) {
        fail('Missing vendor/composer/installed.php; run composer install --no-dev.');
    }

    $installed = require $installedFile;

    if (!is_array($installed) || !isset($installed['versions']) || !is_array($installed['versions'])) {
        fail('vendor/composer/installed.php does not have the expected structure.');
    }

    foreach ($installed['versions'] as $name => $package) {
        if (is_array($package) && ($package['dev_requirement'] ?? false) === true) {
            fail('vendor/ contains a development dependency: ' . $name . '. Run composer install --no-dev.');
        }
    }
}

/**
 * Compiles every languages/*.po into a staged languages/*.mo.
 *
 * Any .mo copied from the working tree is removed first: the archive must
 * contain exactly the catalogues compiled from the tracked .po files, so
 * a stale local .mo can never slip in.
 *
 * @return list<string> Archive paths of the compiled catalogues.
 */
function compileCatalogues(string $root, string $stageDir): array
{
    foreach (glob($stageDir . '/languages/*.mo') ?: [] as $stale) {
        if (!unlink($stale)) {
            fail('Cannot remove staged ' . $stale);
        }
    }

    $compiled = [];
    $catalogues = glob($root . '/languages/*.po') ?: [];
    sort($catalogues, SORT_STRING);

    foreach ($catalogues as $catalogue) {
        $po = file_get_contents($catalogue);

        if ($po === false) {
            fail('Cannot read ' . $catalogue);
        }

        try {
            $mo = compilePoToMo($po, basename($catalogue));
        } catch (RuntimeException $e) {
            fail('Cannot compile translation catalogue: ' . $e->getMessage());
        }

        $name = basename($catalogue, '.po') . '.mo';

        if (file_put_contents($stageDir . '/languages/' . $name, $mo) === false) {
            fail('Cannot write staged languages/' . $name);
        }

        $compiled[] = 'wp-texy/languages/' . $name;
    }

    return $compiled;
}

function buildArchive(string $root, string $tempDir): string
{
    $stageDir = $tempDir . '/wp-texy';
    $zipPath = $tempDir . '/wp-texy.zip';

    if (!mkdir($stageDir, 0777, true) && !is_dir($stageDir)) {
        fail('Cannot create ' . $stageDir);
    }

    foreach (['texy.php', 'uninstall.php', 'index.php', 'readme.txt', 'LICENSE', 'CHANGELOG.md'] as $file) {
        if (!copy($root . '/' . $file, $stageDir . '/' . $file)) {
            fail('Cannot copy ' . $file);
        }
    }

    foreach (['src', 'languages', 'vendor', 'assets'] as $directory) {
        copyTree(
            $root . '/' . $directory,
            $stageDir . '/' . $directory,
            $directory === 'vendor' ? ['bin'] : [],
        );
    }

    $compiledCatalogues = compileCatalogues($root, $stageDir);

    if (!is_file($stageDir . '/vendor/autoload.php')) {
        fail('Staging does not contain vendor/autoload.php.');
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            continue;
        }

        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($tempDir) + 1));
        $files[$relative] = $item->getPathname();
    }

    validateArchiveFiles($files);
    writeDeterministicZip($zipPath, $files);

    if (!class_exists(PharData::class)) {
        fail('The Phar PHP extension is not available for ZIP verification.');
    }

    $verify = new PharData($zipPath);

    foreach (['wp-texy/vendor/autoload.php', 'wp-texy/vendor/texy/texy/src/Texy.php', 'wp-texy/texy.php', 'wp-texy/uninstall.php', ...$compiledCatalogues] as $required) {
        if (!$verify->offsetExists($required)) {
            fail('ZIP does not contain ' . $required);
        }
    }

    unset($verify);

    return $zipPath;
}

function main(string $root, string $buildDir, string $zipPath): void
{
    global $tempDir;

    validateInputs($root);

    if (file_exists($buildDir) && !is_dir($buildDir)) {
        fail('build/ exists but is not a directory.');
    }

    $tempDir = $root . '/.build-tmp-' . bin2hex(random_bytes(6));

    if (!mkdir($tempDir, 0777, true) && !is_dir($tempDir)) {
        fail('Cannot create a temporary directory.');
    }

    $tempZip = buildArchive($root, $tempDir);

    if (!is_dir($buildDir) && !mkdir($buildDir, 0777, true) && !is_dir($buildDir)) {
        fail('Cannot create build/.');
    }

    // rename() replaces an existing target atomically (POSIX and Windows).
    // On failure, the original ZIP remains untouched.
    if (!rename($tempZip, $zipPath)) {
        fail('Cannot replace the resulting ZIP.');
    }

    $oldStage = $buildDir . '/wp-texy';

    if (is_dir($oldStage)) {
        removeTree($oldStage);
    }

    removeTree($tempDir);
    $tempDir = null;

    echo 'Created: ' . $zipPath . PHP_EOL;
    echo 'Size: ' . number_format((int) filesize($zipPath)) . " B\n";
}

register_shutdown_function(static function () use (&$tempDir): void {
    if (is_string($tempDir) && $tempDir !== '') {
        removeTree($tempDir);
    }
});

main($root, $buildDir, $zipPath);
