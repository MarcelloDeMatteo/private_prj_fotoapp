<?php
declare(strict_types=1);

use FotoApp\MigrationPreflight;
use FotoApp\MigrationTest;
use FotoApp\MySqlConnection;
use FotoApp\MySqlManifestStore;

if (strpos((string)getenv('FOTOAPP_MYSQL_DATABASE'), 'fotoapp_test_') !== 0) {
    throw new RuntimeException('Nur eine explizite Testdatenbank verwenden.');
}
require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MySqlManifestStore.php';
require __DIR__ . '/../src/MaintenanceGate.php';
require __DIR__ . '/../src/MigrationPreflight.php';
require __DIR__ . '/../src/MigrationTest.php';

$db = MySqlConnection::connect();
if ((int)$db->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== 0) {
    throw new RuntimeException('Manifesttabelle ist nicht leer.');
}
$root = sys_get_temp_dir() . '/fotoapp-test-import-' . bin2hex(random_bytes(8));
$source = $root . '/source';
$target = $root . '/target';
foreach ([$root, $source, $source . '/storage', $source . '/storage/data', $source . '/storage/manifests',
    $source . '/uploads', $target, $target . '/migration', $target . '/uploads'] as $directory) {
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
    }
}
try {
    $sqlite = new PDO('sqlite:' . $source . '/storage/app.sqlite');
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlite->exec('CREATE TABLE users (id INTEGER, username TEXT, password_hash TEXT, role TEXT, active INTEGER, created_at TEXT, updated_at TEXT)');
    $sqlite->exec("INSERT INTO users VALUES (501, 'fixture', 'fixture-hash', 'admin', 1, '2026-01-01', '2026-01-01')");
    $db->exec("INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (501, 'fixture', 'fixture-hash', 'admin', 1, '2026-01-01', '2026-01-01')");
    for ($i = 0; $i <= 11; $i++) {
        $id = $i === 11 ? 'z_extra' : sprintf('a_%02d', $i);
        $order = $i === 11 ? 'order_00' : sprintf('order_%02d', $i);
        $photos = [];
        $photoCount = $i === 11 ? 2 : 1;
        for ($j = 0; $j < $photoCount; $j++) {
            $name = $id . '_' . $j . '.jpg';
            file_put_contents($source . '/uploads/' . $name, 'fixture-' . $name);
            $photos[] = ['photo_id' => $name, 'file_name' => $name, 'local_path' => '/old/uploads/' . $name];
        }
        $manifest = [
            'manifest_id' => $id, 'order_number' => $order, 'category_code' => 'WE',
            'category_label' => 'Wareneingang', 'username' => 'fixture', 'user_id' => 501,
            'created_at' => '2026-01-01', 'updated_at' => '2026-01-01',
            'search_blob' => $order, 'photos' => $photos,
        ];
        file_put_contents($source . '/storage/manifests/' . $id . '.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    }
    file_put_contents($source . '/storage/manifests/.broadcast_message.json', '{}');
    $entries = static function (string $path): array {
        $items = scandir($path);
        if ($items === false) {
            throw new RuntimeException('Fixture-Verzeichnis nicht lesbar.');
        }
        $result = [];
        foreach (array_diff($items, ['.', '..']) as $name) {
            $result[$name] = ['type' => is_dir($path . '/' . $name) ? 'dir' : 'file'];
        }
        return $result;
    };
    $stat = static function (string $path): array {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            throw new RuntimeException('Fixture-Datei fehlt.');
        }
        $size = filesize($path);
        $mtime = filemtime($path);
        if ($size === false || $mtime === false) {
            throw new RuntimeException('Fixture-Datei fehlt.');
        }
        return ['size' => $size, 'mtime' => $mtime];
    };
    $download = static function (string $path, $stream): void {
        $input = fopen($path, 'rb');
        if ($input === false) {
            throw new RuntimeException('Fixture-Datei fehlt.');
        }
        try {
            if (stream_copy_to_stream($input, $stream) === false) {
                throw new RuntimeException('Fixture-Datei nicht kopiert.');
            }
        } finally {
            fclose($input);
        }
    };
    $events = [];
    $progress = static function (array $event) use (&$events): void { $events[] = $event; };
    $runner = new MigrationTest($entries, $stat, $download, $progress, $target, $db);
    $config = ['storage_path' => $source . '/storage', 'uploads_path' => $source . '/uploads', 'user_source' => 'sqlite'];
    $result = $runner->run($config);
    if ($result['test_orders'] !== 10 || $result['test_manifests'] !== 11 || $result['test_photos'] !== 12
        || (int)$db->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== 11
        || !is_file($target . '/uploads/z_extra_1.jpg') || is_file($target . '/uploads/a_10_0.jpg')) {
        throw new RuntimeException('Zehn vollstaendige Gruppen wurden nicht korrekt uebernommen.');
    }
    $store = new MySqlManifestStore($db);
    $last = $store->get('z_extra');
    if (($last['photos'][1]['local_path'] ?? '') !== $target . '/uploads/z_extra_1.jpg'
        || !in_array('selecting', array_column($events, 'phase'), true)
        || !in_array('importing', array_column($events, 'phase'), true)) {
        throw new RuntimeException('Bildpfad oder Fortschritt stimmt nicht.');
    }
    try {
        $runner->run($config);
        throw new RuntimeException('Doppelter Testimport wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'existiert bereits')) {
            throw $error;
        }
    }
    $db->exec('DELETE FROM manifests');
    foreach (glob($target . '/uploads/*') as $path) {
        unlink($path);
    }
    $collision = json_decode((string)file_get_contents($source . '/storage/manifests/a_05.json'), true, 512, JSON_THROW_ON_ERROR);
    $store->insert($collision);
    try {
        $runner->run($config);
        throw new RuntimeException('Auftragskonflikt wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'existiert bereits')) {
            throw $error;
        }
    }
    if ((int)$db->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== 1 || glob($target . '/uploads/*') !== []) {
        throw new RuntimeException('Teilimport wurde nicht zurueckgerollt.');
    }
    $db->exec('DELETE FROM manifests');
    unlink($source . '/uploads/a_00_0.jpg');
    try {
        $runner->run($config);
        throw new RuntimeException('Fehlendes Bild wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'Fehlendes Bild wurde akzeptiert.') {
            throw $error;
        }
    }
    if ((int)$db->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== 0 || glob($target . '/uploads/*') !== []) {
        throw new RuntimeException('Bei fehlendem Bild wurde ein Teilimport uebernommen.');
    }
    echo "MigrationTestTest erfolgreich\n";
} finally {
    $db->exec("DELETE FROM manifests WHERE user_id = 501");
    $db->exec("DELETE FROM users WHERE id = 501 AND username = 'fixture'");
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($root);
}
