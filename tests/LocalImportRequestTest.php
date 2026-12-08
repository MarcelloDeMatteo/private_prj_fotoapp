<?php
declare(strict_types=1);

use FotoApp\LocalImportRequest;

require __DIR__ . '/../src/LocalImportRequest.php';

$storage = sys_get_temp_dir() . '/fotoapp-request-' . bin2hex(random_bytes(8));
$dirs = [$storage, $storage . '/data', $storage . '/migration', $storage . '/migration/local-import'];
foreach ($dirs as $dir) {
    if (!mkdir($dir)) {
        throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
    }
}
try {
    try {
        LocalImportRequest::enqueue($storage);
        throw new RuntimeException('Fehlendes Paket wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Exportpaket')) {
            throw $error;
        }
    }
    file_put_contents($storage . '/migration/local-import/package.json', '{}');
    LocalImportRequest::enqueue($storage);
    $request = json_decode((string)file_get_contents($storage . '/data/migration-local-import.request'), true, 512, JSON_THROW_ON_ERROR);
    if (($request['confirmed'] ?? null) !== true) {
        throw new RuntimeException('Importauftrag wurde nicht gespeichert.');
    }
    try {
        LocalImportRequest::enqueue($storage);
        throw new RuntimeException('Doppelter Importauftrag wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'bereits')) {
            throw $error;
        }
    }
    echo "LocalImportRequestTest erfolgreich\n";
} finally {
    foreach ([$storage . '/migration/local-import/package.json', $storage . '/data/migration-local-import.request', $storage . '/data/migration.lock'] as $file) {
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException('Testdatei konnte nicht entfernt werden.');
        }
    }
    foreach (array_reverse($dirs) as $dir) {
        if (is_dir($dir) && !rmdir($dir)) {
            throw new RuntimeException('Testverzeichnis konnte nicht entfernt werden.');
        }
    }
}
