<?php
declare(strict_types=1);

use FotoApp\MaintenanceGate;
use FotoApp\MigrationApply;
use FotoApp\MigrationPreflight;
use FotoApp\MySqlConnection;
use FotoApp\MySqlManifestStore;

require __DIR__ . '/../src/MaintenanceGate.php';
require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MySqlManifestStore.php';
require __DIR__ . '/../src/MigrationPreflight.php';
require __DIR__ . '/../src/MigrationApply.php';

if (!str_starts_with((string)getenv('FOTOAPP_MYSQL_DATABASE'), 'fotoapp_test_')) {
    throw new RuntimeException('Nur eine explizite Testdatenbank verwenden.');
}
$target = MySqlConnection::connect();
if ($target->query('SHOW FULL TABLES')->fetch() !== false) {
    throw new RuntimeException('Testdatenbank ist nicht leer.');
}
$target->exec((string)file_get_contents(__DIR__ . '/../database/mysql.sql'));
$root = sys_get_temp_dir() . '/fotoapp-apply-' . bin2hex(random_bytes(8));
$dirs = [$root, $root . '/target', $root . '/target/data', $root . '/target/uploads',
    $root . '/target/manifests', $root . '/stage', $root . '/stage/storage',
    $root . '/stage/storage/data', $root . '/stage/storage/manifests', $root . '/stage/uploads'];
foreach ($dirs as $dir) {
    if (!mkdir($dir)) {
        throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
    }
}
$sqlite = null;
try {
    $target->exec("INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (1, 'old', 'oldhash', 'admin', 1, 'a', 'a')");
    $old = ['manifest_id' => 'old', 'user_id' => 1, 'order_number' => 'old', 'photos' => []];
    (new MySqlManifestStore($target))->save($old);
    file_put_contents($root . '/target/uploads/old.jpg', 'old photo');
    file_put_contents($root . '/target/data/settings.json', '{"app_name":"old"}');
    file_put_contents($root . '/target/data/database.json', 'target database config');
    file_put_contents($root . '/target/data/migration-config.json', 'target migration config');
    $sqlite = new PDO('sqlite:' . $root . '/stage/storage/app.sqlite');
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlite->exec((string)file_get_contents(__DIR__ . '/../database/schema.sql'));
    $insert = $sqlite->prepare('INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([42, 'source', password_hash('fixture-password', PASSWORD_DEFAULT), 'admin', 1, 'a', 'a']);
    $insert = null;
    $sqlite = null;
    file_put_contents($root . '/stage/uploads/new.jpg', 'new photo');
    file_put_contents($root . '/stage/storage/data/settings.json', '{"app_name":"source"}');
    file_put_contents($root . '/stage/storage/data/migration-config.json', 'source migration config');
    $manifestPath = $root . '/stage/storage/manifests/source.json';
    $manifest = [
        'manifest_id' => 'source', 'order_number' => str_repeat('x', 300), 'user_id' => 42,
        'photos' => [['file_name' => 'new.jpg', 'local_path' => '/old/uploads/new.jpg']],
    ];
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    $preflight = new MigrationPreflight($root . '/stage');
    $apply = new MigrationApply($root . '/target', $target);
    try {
        $apply->run($root . '/stage', $preflight);
        throw new RuntimeException('Ungueltiger Import wurde akzeptiert.');
    } catch (PDOException $error) {
        if ((string)$target->query('SELECT username FROM users WHERE id = 1')->fetchColumn() !== 'old'
            || !is_file($root . '/target/uploads/old.jpg') || is_file($root . '/target/cutover.json')) {
            throw new RuntimeException('Fehlgeschlagener Import wurde nicht zurueckgerollt.', 0, $error);
        }
    }
    $manifest['order_number'] = 'source';
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    if (!symlink($root . '/target/data/database.json', $root . '/stage/storage/data/unsafe')) {
        throw new RuntimeException('Testlink konnte nicht erstellt werden.');
    }
    try {
        $apply->run($root . '/stage', $preflight);
        throw new RuntimeException('Unsicherer Dateipfad wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Unsicherer Dateipfad')
            || (string)$target->query('SELECT username FROM users WHERE id = 1')->fetchColumn() !== 'old'
            || !is_file($root . '/target/uploads/old.jpg') || !is_file($root . '/stage/uploads/new.jpg')
            || !is_file($manifestPath) || is_file($root . '/target/cutover.json')) {
            throw new RuntimeException('Datei-Rollback nach Fehler fehlgeschlagen.', 0, $error);
        }
    } finally {
        unlink($root . '/stage/storage/data/unsafe');
    }
    $result = $apply->run($root . '/stage', $preflight);
    $manifest['photos'][0]['local_path'] = $root . '/target/uploads/new.jpg';
    $settings = json_decode((string)file_get_contents($root . '/target/data/settings.json'), true, 512, JSON_THROW_ON_ERROR);
    if ($result['users'] !== 1 || $result['manifests'] !== 1 || $result['photos'] !== 1
        || (string)$target->query('SELECT username FROM users WHERE id = 42')->fetchColumn() !== 'source'
        || (new MySqlManifestStore($target))->get('source') !== $manifest
        || !is_file($root . '/target/uploads/new.jpg') || is_file($root . '/target/uploads/old.jpg')
        || file_get_contents($root . '/target/data/database.json') !== 'target database config'
        || file_get_contents($root . '/target/data/migration-config.json') !== 'target migration config'
        || ($settings['app_name'] ?? '') !== 'source' || ($settings['retention']['enabled'] ?? null) !== false
        || !is_file($root . '/target/data/auth-epoch') || is_file($root . '/target/cutover.json')
        || !is_file($result['backup'] . '/users.jsonl') || !is_file($result['backup'] . '/uploads/old.jpg')) {
        throw new RuntimeException('Uebernahme oder Sicherung stimmt nicht.');
    }
    echo "MigrationApplyTest erfolgreich\n";
} finally {
    $sqlite = null;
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
