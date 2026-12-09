<?php
declare(strict_types=1);

use FotoApp\MySqlConnection;
use FotoApp\PhotoRepository;
use FotoApp\PhotoStorage;

if (strpos((string)getenv('FOTOAPP_MYSQL_DATABASE'), 'fotoapp_test_') !== 0) {
    throw new RuntimeException('Nur eine explizite Testdatenbank verwenden.');
}
require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MySqlManifestStore.php';
require __DIR__ . '/../src/PhotoRepository.php';
require __DIR__ . '/../src/PhotoStorage.php';

$db = MySqlConnection::connect();
if ((int)$db->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== 0) {
    throw new RuntimeException('Manifesttabelle ist nicht leer.');
}
$dir = sys_get_temp_dir() . '/fotoapp-manifest-test-' . bin2hex(random_bytes(8));
if (!mkdir($dir)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
define('FotoApp\APP_MANIFESTS', $dir);
define('FotoApp\APP_UPLOADS', $dir);

try {
    $manifest = [
        'manifest_id' => 'order_1',
        'order_number' => 'AB_123',
        'category_code' => 'WE',
        'category_label' => 'Wareneingang',
        'username' => 'Alice',
        'user_id' => 42,
        'created_at' => date('c'),
        'updated_at' => date('c'),
        'search_blob' => 'ab_123 we wareneingang alice',
        'photos' => [['photo_id' => 'photo1', 'file_name' => 'co_AB_123_WE_011.jpg', 'local_path' => $dir . '/co_AB_123_WE_011.jpg']],
    ];
    file_put_contents($dir . '/order_1.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/import-manifests.php') . ' ' . escapeshellarg($dir);
    exec($command . ' 2>&1', $output, $status);
    if ($status !== 0) {
        throw new RuntimeException('Manifestimport fehlgeschlagen: ' . implode("\n", $output));
    }

    putenv('FOTOAPP_DB_DRIVER=mysql');
    $repo = new PhotoRepository();
    $sequence = new ReflectionMethod(PhotoStorage::class, 'nextSequenceForOrderCategory');
    if ($sequence->invoke(new PhotoStorage([]), 'AB_123', 'WE') !== 12) {
        throw new RuntimeException('Die Sequenz bereits importierter, lokal fehlender Fotos wurde nicht beruecksichtigt.');
    }
    if ($repo->getManifest('order_1') !== $manifest || count($repo->search('_123', 'WE', 'ali', 42)) !== 1) {
        throw new RuntimeException('Import oder Suche stimmt nicht.');
    }
    if (count($repo->search('nomatch', '', '', null)) !== 0 || count($repo->search('', '', '', 99)) !== 0) {
        throw new RuntimeException('Suchfilter stimmt nicht.');
    }
    if (count($repo->recentForUser(42, true)) !== 1 || count($repo->manifestsForGroup('AB_123', 'WE', 42, date('Y-m-d'))) !== 1) {
        throw new RuntimeException('Auftragslisten stimmen nicht.');
    }
    if ($repo->countOrdersByPeriod()['all'] !== 1) {
        throw new RuntimeException('Auftragszaehler stimmt nicht.');
    }
    foreach (['order_2' => 'AB_123', 'order_3' => 'AB_124', 'order_4' => 'AB_125'] as $id => $order) {
        $extra = $manifest;
        $extra['manifest_id'] = $id;
        $extra['order_number'] = $order;
        $extra['search_blob'] = strtolower($order);
        $repo->saveManifest($extra);
    }
    $firstPage = $repo->searchPage('AB_', '', '', 42, 1, 2);
    $secondPage = $repo->searchPage('AB_', '', '', 42, 2, 2);
    $firstOrders = array_unique(array_column($firstPage['results'], 'order_number'));
    $secondOrders = array_unique(array_column($secondPage['results'], 'order_number'));
    if (!$firstPage['hasNext'] || $secondPage['hasNext'] || count($firstOrders) !== 2
        || count($secondOrders) !== 1 || array_intersect($firstOrders, $secondOrders) !== []
        || count($firstPage['results']) + count($secondPage['results']) !== 4
        || $repo->searchPage('AB_', '', '', 99, 1, 2)['results'] !== []) {
        throw new RuntimeException('Gruppierte Suchseiten oder Benutzerfilter stimmen nicht.');
    }
    for ($i = 0; $i < 11; $i++) {
        $extra = $manifest;
        $extra['manifest_id'] = 'paging_' . $i;
        $extra['order_number'] = 'PAGE_' . $i;
        $extra['search_blob'] = strtolower($extra['order_number']);
        $repo->saveManifest($extra);
    }
    $firstPage = $repo->searchPage('', '', '', 42, 1, 10);
    $secondPage = $repo->searchPage('', '', '', 42, 2, 10);
    $firstOrders = array_unique(array_column($firstPage['results'], 'order_number'));
    $secondOrders = array_unique(array_column($secondPage['results'], 'order_number'));
    if (!$firstPage['hasNext'] || $secondPage['hasNext'] || count($firstOrders) !== 10
        || count($secondOrders) !== 4 || array_intersect($firstOrders, $secondOrders) !== []
        || count($repo->searchPage('PAGE_10', '', '', 42, 1, 10)['results']) !== 1) {
        throw new RuntimeException('Ungefilterte Zehnerseiten oder Suche stimmen nicht.');
    }
    $db->exec("DELETE FROM manifests WHERE LEFT(manifest_id, 7) = 'paging_'");
    $db->exec("DELETE FROM manifests WHERE manifest_id IN ('order_2', 'order_3', 'order_4')");
    $manifest['order_number'] = 'updated';
    $repo->saveManifest($manifest);
    if (($repo->getManifest('order_1')['order_number'] ?? '') !== 'updated') {
        throw new RuntimeException('Manifestaktualisierung fehlgeschlagen.');
    }
    $output = [];
    exec($command . ' 2>&1', $output, $status);
    if ($status === 0 || ($repo->getManifest('order_1')['order_number'] ?? '') !== 'updated') {
        throw new RuntimeException('Import in nicht leere Tabelle wurde nicht abgelehnt.');
    }
    $repo->deleteManifest('order_1', new PhotoStorage([]));
    file_put_contents($dir . '/invalid.json', '{');
    $output = [];
    exec($command . ' 2>&1', $output, $status);
    if ($status === 0 || $repo->getManifest('order_1') !== null) {
        throw new RuntimeException('Fehlgeschlagener Manifestimport wurde nicht zurueckgerollt.');
    }
    echo "MySqlManifestTest erfolgreich\n";
} finally {
    foreach ([$dir . '/order_1.json', $dir . '/invalid.json'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($dir);
}
