<?php
declare(strict_types=1);

use FotoApp\Installer;
use FotoApp\MySqlConnection;

require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/Installer.php';

$database = (string)getenv('FOTOAPP_MYSQL_DATABASE');
if (!str_starts_with($database, 'fotoapp_test_')) {
    throw new RuntimeException('Nur eine explizite Testdatenbank verwenden.');
}
$config = [
    'host' => (string)getenv('FOTOAPP_MYSQL_HOST'),
    'port' => (string)getenv('FOTOAPP_MYSQL_PORT'),
    'database' => $database,
    'user' => (string)getenv('FOTOAPP_MYSQL_USER'),
    'password' => (string)getenv('FOTOAPP_MYSQL_PASSWORD'),
];
$pdo = MySqlConnection::connectWithConfig($config);
if ($pdo->query('SHOW FULL TABLES')->fetch() !== false) {
    throw new RuntimeException('Testdatenbank ist nicht leer.');
}
$root = sys_get_temp_dir() . '/fotoapp-installer-test-' . bin2hex(random_bytes(8));
$other = $root . '-other';
try {
    $installer = new Installer($root, __DIR__ . '/../database/mysql.sql');
    $installer->install($config, 'testadmin', 'correct horse battery');
    $stored = json_decode((string)file_get_contents($root . '/data/database.json'), true, 512, JSON_THROW_ON_ERROR);
    if ($stored !== $config) {
        throw new RuntimeException('MySQL-Konfiguration wurde nicht korrekt gespeichert.');
    }
    $row = $pdo->query('SELECT username, password_hash, role FROM users')->fetch();
    if (!$row || $row['username'] !== 'testadmin' || $row['role'] !== 'admin'
        || !password_verify('correct horse battery', $row['password_hash'])) {
        throw new RuntimeException('Administrator wurde nicht korrekt angelegt.');
    }
    try {
        $installer->install($config, 'second', 'another strong password');
        throw new RuntimeException('Erneute Einrichtung wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'bereits eingerichtet')) {
            throw $error;
        }
    }
    try {
        (new Installer($other, __DIR__ . '/../database/mysql.sql'))->install($config, 'second', 'another strong password');
        throw new RuntimeException('Nicht leere Datenbank wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'nicht leer')) {
            throw $error;
        }
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 1 || is_file($other . '/data/database.json')) {
        throw new RuntimeException('Abgelehnte Einrichtung hat Daten veraendert.');
    }
    echo "InstallerTest erfolgreich\n";
} finally {
    foreach ([$root, $other] as $dir) {
        foreach ([$dir . '/data/database.json', $dir . '/setup.lock'] as $file) {
            if (is_file($file) && !unlink($file)) {
                throw new RuntimeException('Testdatei konnte nicht entfernt werden.');
            }
        }
        foreach ([$dir . '/data', $dir] as $path) {
            if (is_dir($path) && !rmdir($path)) {
                throw new RuntimeException('Testverzeichnis konnte nicht entfernt werden.');
            }
        }
    }
}
