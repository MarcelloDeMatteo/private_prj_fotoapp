<?php
declare(strict_types=1);

use FotoApp\LocalExport;
use FotoApp\MaintenanceGate;
use FotoApp\MigrationApply;
use FotoApp\MigrationPackage;
use FotoApp\MigrationPreflight;
use FotoApp\MySqlConnection;
use FotoApp\MySqlManifestStore;

foreach (['MaintenanceGate', 'MySqlConnection', 'MySqlManifestStore', 'MigrationPreflight', 'MigrationPackage', 'MigrationApply', 'LocalExport'] as $class) {
    require __DIR__ . '/../src/' . $class . '.php';
}
$sourceName = (string)getenv('FOTOAPP_MYSQL_DATABASE');
$targetName = (string)getenv('FOTOAPP_TEST_TARGET_DATABASE');
if (!str_starts_with($sourceName, 'fotoapp_test_') || !str_starts_with($targetName, 'fotoapp_test_') || $sourceName === $targetName) {
    throw new RuntimeException('Zwei unterschiedliche explizite Testdatenbanken verwenden.');
}
$source = MySqlConnection::connect();
putenv('FOTOAPP_MYSQL_DATABASE=' . $targetName);
$target = MySqlConnection::connect();
putenv('FOTOAPP_MYSQL_DATABASE=' . $sourceName);
foreach ([$source, $target] as $database) {
    if ($database->query('SHOW FULL TABLES')->fetch() !== false) {
        throw new RuntimeException('Testdatenbank ist nicht leer.');
    }
    $database->exec((string)file_get_contents(__DIR__ . '/../database/mysql.sql'));
}
$root = sys_get_temp_dir() . '/fotoapp-local-export-' . bin2hex(random_bytes(8));
$dirs = [$root, $root . '/source', $root . '/source/data', $root . '/source/uploads',
    $root . '/target', $root . '/target/data', $root . '/target/uploads', $root . '/target/manifests'];
foreach ($dirs as $dir) {
    if (!mkdir($dir)) {
        throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
    }
}
try {
    $source->exec("INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (42, 'source', 'hash', 'admin', 1, 'a', 'a')");
    $manifest = ['manifest_id' => 'order', 'order_number' => 'order', 'user_id' => 42,
        'photos' => [['file_name' => 'photo.jpg', 'local_path' => '/old/uploads/photo.jpg']]];
    (new MySqlManifestStore($source))->save($manifest);
    file_put_contents($root . '/source/uploads/photo.jpg', 'photo');
    file_put_contents($root . '/source/data/settings.json', '{"app_name":"Source"}');
    file_put_contents($root . '/source/data/database.json', 'secret excluded');
    file_put_contents($root . '/source/data/users.json', 'stale users excluded');
    $result = (new LocalExport($root . '/source', $source, __DIR__ . '/../database/schema.sql'))->run();
    $package = new MigrationPackage($result['path']);
    if ($result['users'] !== 1 || $result['manifests'] !== 1 || $result['photos'] !== 1
        || $package->verify() !== $result['entries']
        || is_file($result['path'] . '/storage/data/database.json')
        || is_file($result['path'] . '/storage/data/users.json')) {
        throw new RuntimeException('Lokaler Export ist unvollstaendig oder enthaelt Laufzeitkonfiguration.');
    }
    file_put_contents($result['path'] . '/uploads/photo.jpg', 'wrong');
    try {
        $package->verify();
        throw new RuntimeException('Veraendertes Paket wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'unvollstaendig oder veraendert')) {
            throw $error;
        }
    }
    file_put_contents($result['path'] . '/uploads/photo.jpg', 'photo');
    $package->verify();
    $preflight = new MigrationPreflight($result['path'], 'sqlite');
    $import = (new MigrationApply($root . '/target', $target))->run($result['path'], $preflight);
    if ($import['users'] !== 1 || $import['manifests'] !== 1
        || $target->query('SELECT username FROM users WHERE id=42')->fetchColumn() !== 'source'
        || !is_file($root . '/target/uploads/photo.jpg')) {
        throw new RuntimeException('Lokaler Export konnte nicht uebernommen werden.');
    }
    echo "LocalExportTest erfolgreich\n";
} finally {
    $source = null;
    $target = null;
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                throw new RuntimeException('Unerwarteter Link im Testverzeichnis.');
            }
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($root);
    }
}
