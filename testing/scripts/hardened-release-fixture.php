<?php
/**
 * Disposable hardened-release fixture. This is not an operator deployment tool.
 * It admits only the fixed mounted candidate and fixed test WordPress root.
 */

declare(strict_types=1);

$archive_path = '/kiln-input/kiln-mcp.zip';
$plugin_path  = '/var/www/html/wp-content/plugins/kiln-mcp';
$mode         = $argv[1] ?? '';
if (!in_array($mode, array('install', 'verify'), true) || !class_exists(ZipArchive::class)) {
    throw new RuntimeException('Hardened release fixture is unavailable.');
}

$zip = new ZipArchive();
if (true !== $zip->open($archive_path)) {
    throw new RuntimeException('Hardened release fixture could not open its candidate.');
}
$expected = array();
$seen = array();
$total = 0;
for ($i = 0; $i < $zip->count(); ++$i) {
    $stat = $zip->statIndex($i);
    if (!is_array($stat) || !isset($stat['name'], $stat['size']) || !is_string($stat['name'])) {
        throw new RuntimeException('Hardened release has an invalid entry.');
    }
    $name = $stat['name'];
    if (!str_starts_with($name, 'kiln-mcp/') || isset($seen[$name])
        || 1 !== preg_match('~\\A[A-Za-z0-9._/-]+\\z~D', $name)
        || str_contains($name, '//')) {
        throw new RuntimeException('Hardened release has an inadmissible entry.');
    }
    foreach (explode('/', rtrim($name, '/')) as $part) {
        if ('' === $part || '.' === $part || '..' === $part) {
            throw new RuntimeException('Hardened release has an unsafe path.');
        }
    }
    $ops = 0;
    $attributes = 0;
    if (!$zip->getExternalAttributesIndex($i, $ops, $attributes)
        || 0120000 === (($attributes >> 16) & 0170000)) {
        throw new RuntimeException('Hardened release has unsafe metadata.');
    }
    $seen[$name] = true;
    if (str_ends_with($name, '/')) {
        continue;
    }
    $total += $stat['size'];
    if ($stat['size'] < 0 || $total > 67108864 || count($expected) >= 4096) {
        throw new RuntimeException('Hardened release exceeds fixture limits.');
    }
    $content = $zip->getFromIndex($i);
    if (!is_string($content)) {
        throw new RuntimeException('Hardened release member is unreadable.');
    }
    $expected[substr($name, strlen('kiln-mcp/'))] = hash('sha256', $content);
}
if (!isset($expected['kiln-mcp.php'], $expected['vendor/autoload.php'])) {
    throw new RuntimeException('Hardened release is missing required runtime files.');
}

if ('install' === $mode) {
    if (file_exists($plugin_path) || is_link($plugin_path)) {
        throw new RuntimeException('Hardened release fixture refuses to replace a plugin.');
    }
    // Stage on the same disposable volume; cross-device directory renames fail.
    // Nginx has not started, and this root-owned directory is private.
    $stage = dirname($plugin_path) . '/.kiln-release-' . bin2hex(random_bytes(12));
    if (!mkdir($stage, 0700) || !$zip->extractTo($stage)
        || !rename($stage . '/kiln-mcp', $plugin_path) || !rmdir($stage)) {
        throw new RuntimeException('Hardened release fixture installation failed.');
    }
}
$zip->close();

if (!is_dir($plugin_path) || is_link($plugin_path)) {
    throw new RuntimeException('Hardened release installation is absent.');
}
$actual = array();
$entries = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($plugin_path, FilesystemIterator::SKIP_DOTS)
);
foreach ($entries as $entry) {
    if ($entry->isLink() || !$entry->isFile()) {
        throw new RuntimeException('Hardened release installation has an unexpected file.');
    }
    $relative = substr($entry->getPathname(), strlen($plugin_path) + 1);
    $actual[$relative] = hash_file('sha256', $entry->getPathname());
}
ksort($actual);
ksort($expected);
if ($actual !== $expected) {
    throw new RuntimeException('Hardened release installation differs from its ZIP.');
}
echo 'Hardened release ZIP matches installed runtime: ' . count($actual) . " files.\n";
