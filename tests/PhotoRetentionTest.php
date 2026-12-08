<?php
declare(strict_types=1);

use FotoApp\MySqlConnection;
use FotoApp\MySqlManifestStore;
use FotoApp\PhotoRetention;

if (strpos((string)getenv('FOTOAPP_MYSQL_DATABASE'), 'fotoapp_test_') !== 0) {
    throw new RuntimeException('Nur eine explizite Testdatenbank verwenden.');
}
require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MySqlManifestStore.php';
require __DIR__ . '/../src/PhotoRetention.php';

$db = MySqlConnection::connect();
if ((int)$db->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== 0) {
    throw new RuntimeException('Manifesttabelle ist nicht leer.');
}
$dir = sys_get_temp_dir() . '/fotoapp-retention-test-' . bin2hex(random_bytes(8));
$quarantine = $dir . '/quarantine';
if (!mkdir($dir)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
$names = ['old.jpg', 'shared.jpg', 'young.jpg', 'unknown.jpg', 'orphan.jpg', 'rollback.jpg'];
try {
    foreach ($names as $name) {
        file_put_contents($dir . '/' . $name, 'fixture');
    }
    $old = date('c', time() - 201 * 86400);
    $young = date('c', time() - 199 * 86400);
    $manifest = [
        'manifest_id' => 'retention_test',
        'order_number' => 'order',
        'category_code' => 'WE',
        'category_label' => 'Wareneingang',
        'username' => 'test',
        'user_id' => 42,
        'created_at' => $old,
        'updated_at' => $young,
        'search_blob' => 'order',
        'photos' => [
            ['photo_id' => 'a', 'file_name' => 'old.jpg', 'created_at' => $old],
            ['photo_id' => 'b', 'file_name' => 'shared.jpg', 'created_at' => $old],
            ['photo_id' => 'c', 'file_name' => 'shared.jpg', 'created_at' => $young],
            ['photo_id' => 'd', 'file_name' => 'young.jpg', 'created_at' => $young],
            ['photo_id' => 'e', 'file_name' => 'unknown.jpg', 'created_at' => 'invalid'],
            ['photo_id' => 'f', 'file_name' => 'missing.jpg', 'created_at' => $old],
        ],
    ];
    $store = new MySqlManifestStore($db);
    $store->save($manifest);
    $service = new PhotoRetention($db, $dir, $quarantine);
    $preview = $service->run(200, true);
    if ($preview['eligible_files'] !== 1 || $preview['missing_files'] !== 1 || $preview['invalid_references'] !== 1 || !is_file($dir . '/old.jpg')) {
        throw new RuntimeException('Vorschau oder Sicherheitsfilter ist falsch.');
    }
    $result = $service->run(200);
    if ($result['deleted_files'] !== 1 || is_file($dir . '/old.jpg') || !is_file($dir . '/shared.jpg') || !is_file($dir . '/young.jpg') || !is_file($dir . '/unknown.jpg') || !is_file($dir . '/orphan.jpg')) {
        throw new RuntimeException('Aufbewahrung hat falsche Dateien geloescht.');
    }
    $saved = $store->get('retention_test');
    if ($saved === null || count($saved['photos']) !== 5 || $saved['order_number'] !== 'order') {
        throw new RuntimeException('Auftragsmetadaten wurden nicht erhalten.');
    }

    $manifest['manifest_id'] = 'rollback_test';
    $manifest['photos'] = [['photo_id' => 'rollback', 'file_name' => 'rollback.jpg', 'created_at' => $old]];
    $store->save($manifest);
    $manifest['manifest_id'] = 'does_not_exist';
    $stmt = $db->prepare('UPDATE manifests SET payload = ? WHERE manifest_id = ?');
    $stmt->execute([json_encode($manifest, JSON_THROW_ON_ERROR), 'rollback_test']);
    try {
        $service->run(200);
        throw new RuntimeException('Defektes Manifest haette einen Fehler ausloesen muessen.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Manifest konnte nicht aktualisiert')) {
            throw $error;
        }
    }
    if (!is_file($dir . '/rollback.jpg') || is_file($quarantine . '/rollback.jpg')) {
        throw new RuntimeException('Foto wurde nach fehlgeschlagenem Lauf nicht wiederhergestellt.');
    }
    echo "PhotoRetentionTest erfolgreich\n";
} finally {
    foreach ($names as $name) {
        if (is_file($dir . '/' . $name)) {
            unlink($dir . '/' . $name);
        }
        if (is_file($quarantine . '/' . $name)) {
            unlink($quarantine . '/' . $name);
        }
    }
    if (is_dir($quarantine)) {
        rmdir($quarantine);
    }
    rmdir($dir);
}
