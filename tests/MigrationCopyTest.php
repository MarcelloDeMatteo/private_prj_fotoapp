<?php
declare(strict_types=1);

use FotoApp\MigrationCopy;
use FotoApp\MigrationSource;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/MigrationSource.php';
require __DIR__ . '/../src/MigrationCopy.php';

$protocol = getenv('FOTOAPP_TEST_PROTOCOL') ?: 'ftp';
$port = (int)getenv('FOTOAPP_TEST_PORT');
$root = getenv('FOTOAPP_TEST_ROOT');
if ($port < 1 || !is_string($root) || $root === '') {
    throw new RuntimeException('Isolierter Testserver fehlt.');
}
$root = rtrim($root, '/');
$config = [
    'protocol' => $protocol,
    'host' => '127.0.0.1',
    'port' => $port,
    'username' => 'fixture',
    'password' => 'fixture-password',
    'fingerprint' => getenv('FOTOAPP_TEST_FINGERPRINT') ?: '',
    'storage_path' => $root . '/storage',
    'uploads_path' => $root . '/uploads',
];
$stage = sys_get_temp_dir() . '/fotoapp-migration-test-' . bin2hex(random_bytes(8));
try {
    $unsupported = $config;
    $unsupported['protocol'] = 'ftps';
    try {
        new MigrationSource($unsupported);
        throw new RuntimeException('Unbekanntes Protokoll wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Nicht unterstuetztes Migrationsprotokoll')) {
            throw $error;
        }
    }
    if ($protocol === 'sftp') {
        $bad = $config;
        $bad['fingerprint'] = 'SHA256:incorrect';
        try {
            new MigrationSource($bad);
            throw new RuntimeException('Falscher Hostschluessel wurde akzeptiert.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'Hostschluessel')) {
                throw $error;
            }
        }
    }
    $source = new MigrationSource($config);
    $progress = static function (array $result): void {};
    $testCopy = new MigrationCopy($source, $stage . '/test', $progress);
    $testTotal = $testCopy->countFiles($config, true);
    $test = $testCopy->run($config, true);
    if ($testTotal !== 10 || $test['copied'] !== 10 || is_file($stage . '/test/uploads/photo4.jpg')) {
        throw new RuntimeException('Testmigration hat nicht die erwartete begrenzte Menge kopiert.');
    }
    $fullCopy = new MigrationCopy($source, $stage . '/full', $progress);
    $fullTotal = $fullCopy->countFiles($config, false);
    $full = $fullCopy->run($config, false);
    if ($fullTotal !== 16 || $full['copied'] !== 16 || file_get_contents($stage . '/full/uploads/photo4.jpg') !== 'image4'
        || !is_file($stage . '/full/storage/data/123/numeric.json')) {
        throw new RuntimeException('Vollstaendige Kopie stimmt nicht.');
    }
    $again = (new MigrationCopy($source, $stage . '/full', $progress))->run($config, false);
    if ($again['copied'] !== 0 || $again['unchanged'] !== 16) {
        throw new RuntimeException('Unveraenderte Dateien wurden nicht erkannt.');
    }
    echo "MigrationCopyTest {$protocol} erfolgreich\n";
} finally {
    if (is_dir($stage)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($stage);
    }
}
