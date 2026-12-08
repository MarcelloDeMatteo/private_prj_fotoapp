<?php
declare(strict_types=1);

use FotoApp\MigrationPathFinder;

require __DIR__ . '/../src/MigrationConfig.php';
require __DIR__ . '/../src/MigrationPathFinder.php';

$dir = static fn (): array => ['type' => 'dir'];
$file = static fn (): array => ['type' => 'file'];
$tree = [
    '/' => ['app' => $dir(), 'other' => $dir(), 'vendor' => $dir(), 'link' => ['type' => 'other']],
    '/app' => ['storage' => $dir(), 'nested' => $dir()],
    '/app/storage' => ['app.sqlite' => $file(), 'data' => $dir(), 'manifests' => $dir(), 'uploads' => $dir()],
    '/app/nested' => ['storage' => $dir()],
    '/app/nested/storage' => ['app.sqlite' => $file(), 'data' => $dir(), 'manifests' => $dir()],
];
$calls = [];
$finder = new MigrationPathFinder(static function (string $path) use ($tree, &$calls): array {
    $calls[] = $path;
    if (!isset($tree[$path])) {
        throw new RuntimeException('Nicht lesbar: ' . $path);
    }
    return $tree[$path];
});
$result = $finder->find('/');
if (count($result['candidates']) !== 2 || $result['skipped'] !== 1 || $result['limited']
    || $result['candidates'][0] !== ['storage_path' => '/app/storage', 'uploads_path' => '/app/storage/uploads']
    || $result['candidates'][1] !== ['storage_path' => '/app/nested/storage', 'uploads_path' => '']
    || in_array('/vendor', $calls, true) || in_array('/link', $calls, true)) {
    throw new RuntimeException('Quellpfaderkennung oder Begrenzung stimmt nicht.');
}
$result = $finder->find('/app/storage');
if (count($result['candidates']) !== 1 || $result['candidates'][0]['storage_path'] !== '/app/storage') {
    throw new RuntimeException('Direkter Storage-Suchstart stimmt nicht.');
}
try {
    $finder->find('/missing');
    throw new LogicException('Nicht lesbarer Suchstart wurde akzeptiert.');
} catch (RuntimeException $expected) {
}
$many = new MigrationPathFinder(static function (string $path) use ($dir): array {
    if ($path !== '/') {
        return [];
    }
    $entries = [];
    for ($i = 0; $i < 110; $i++) {
        $entries['dir' . $i] = $dir();
    }
    return $entries;
});
if (!$many->find('/')['limited']) {
    throw new RuntimeException('Suchlimit wurde nicht angezeigt.');
}
echo "MigrationPathFinderTest erfolgreich\n";
