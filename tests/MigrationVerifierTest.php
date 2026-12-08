<?php
declare(strict_types=1);

use FotoApp\MigrationVerifier;

require __DIR__ . '/../src/MigrationVerifier.php';

$base = sys_get_temp_dir() . '/fotoapp-verify-' . bin2hex(random_bytes(8));
$directories = [
    $base, $base . '/source', $base . '/source/storage', $base . '/source/storage/data',
    $base . '/source/storage/manifests', $base . '/source/uploads', $base . '/stage',
    $base . '/stage/storage', $base . '/stage/storage/data', $base . '/stage/storage/manifests',
    $base . '/stage/uploads',
];
foreach ($directories as $directory) {
    if (!mkdir($directory)) {
        throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
    }
}
$files = ['storage/app.sqlite' => 'sqlite', 'storage/data/settings.json' => '{}',
    'storage/manifests/order.json' => '{}', 'uploads/photo.jpg' => 'photo'];
try {
    foreach (['source', 'stage'] as $side) {
        foreach ($files as $name => $content) {
            file_put_contents($base . '/' . $side . '/' . $name, $content);
        }
    }
    $entries = static function (string $path): array {
        $result = [];
        foreach (new DirectoryIterator($path) as $entry) {
            if (!$entry->isDot()) {
                $result[$entry->getFilename()] = ['type' => $entry->isDir() ? 'dir' : 'file'];
            }
        }
        return $result;
    };
    $stat = static function (string $path): array {
        clearstatcache(true, $path);
        return ['size' => filesize($path), 'mtime' => filemtime($path)];
    };
    $download = static function (string $path, $stream): void {
        $source = fopen($path, 'rb');
        if ($source === false || stream_copy_to_stream($source, $stream) === false) {
            throw new RuntimeException('Testdatei nicht lesbar.');
        }
        fclose($source);
    };
    $verifier = new MigrationVerifier($entries, $stat, $download, static function (int $count): void {});
    $config = ['storage_path' => $base . '/source/storage', 'uploads_path' => $base . '/source/uploads'];
    if ($verifier->verify($config, $base . '/stage') !== 4) {
        throw new RuntimeException('Pruefzaehler stimmt nicht.');
    }
    file_put_contents($base . '/stage/uploads/photo.jpg', 'wrong');
    try {
        $verifier->verify($config, $base . '/stage');
        throw new RuntimeException('Gleich grosse beschaedigte Datei wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'stimmt bei der Inhaltspruefung nicht')) {
            throw $error;
        }
    }
    file_put_contents($base . '/stage/uploads/photo.jpg', 'photo');
    file_put_contents($base . '/stage/uploads/extra.jpg', 'extra');
    try {
        $verifier->verify($config, $base . '/stage');
        throw new RuntimeException('Zusaetzliche Zieldatei wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Quell- und Zielverzeichnis')) {
            throw $error;
        }
    }
    echo "MigrationVerifierTest erfolgreich\n";
} finally {
    foreach (['source', 'stage'] as $side) {
        foreach (array_keys($files) as $name) {
            $path = $base . '/' . $side . '/' . $name;
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Testdatei konnte nicht entfernt werden.');
            }
        }
    }
    $extra = $base . '/stage/uploads/extra.jpg';
    if (is_file($extra) && !unlink($extra)) {
        throw new RuntimeException('Testdatei konnte nicht entfernt werden.');
    }
    foreach (array_reverse($directories) as $directory) {
        if (is_dir($directory) && !rmdir($directory)) {
            throw new RuntimeException('Testverzeichnis konnte nicht entfernt werden.');
        }
    }
}
