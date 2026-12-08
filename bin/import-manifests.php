<?php
declare(strict_types=1);

use FotoApp\MySqlConnection;
use FotoApp\MySqlManifestStore;

require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MySqlManifestStore.php';

if ($argc !== 2 || !is_dir($argv[1])) {
    fwrite(STDERR, "Aufruf: php bin/import-manifests.php <manifest-snapshot-verzeichnis>\n");
    exit(1);
}

try {
    $target = MySqlConnection::connect();
    $target->beginTransaction();
    if ((int)$target->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== 0) {
        throw new RuntimeException('Die MySQL-Manifesttabelle ist nicht leer; Import abgebrochen.');
    }
    $store = new MySqlManifestStore($target);
    $ids = [];
    $count = 0;
    foreach (new DirectoryIterator($argv[1]) as $file) {
        $name = $file->getFilename();
        if (!$file->isFile() || $name[0] === '.' || strtolower($file->getExtension()) !== 'json') {
            continue;
        }
        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            throw new RuntimeException('Manifest nicht lesbar: ' . $name);
        }
        $manifest = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || !is_string($manifest['manifest_id'] ?? null)) {
            throw new RuntimeException('Ungueltige Manifest-ID: ' . $name);
        }
        $id = $manifest['manifest_id'];
        if (preg_replace('/[^a-zA-Z0-9_\-]/', '_', $id) . '.json' !== $name || isset($ids[$id])) {
            throw new RuntimeException('Manifest-ID und Dateiname stimmen nicht ueberein oder sind doppelt: ' . $name);
        }
        $ids[$id] = true;
        $store->save($manifest);
        $count++;
    }
    if ($count === 0) {
        throw new RuntimeException('Keine Manifeste gefunden.');
    }
    $target->commit();
    echo "Importierte Manifeste: {$count}\n";
} catch (Throwable $error) {
    if (isset($target) && $target->inTransaction()) {
        $target->rollBack();
    }
    fwrite(STDERR, 'Import fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
