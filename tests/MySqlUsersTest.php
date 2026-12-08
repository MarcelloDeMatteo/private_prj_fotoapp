<?php
declare(strict_types=1);

use FotoApp\Database;
use FotoApp\MySqlConnection;

if (strpos((string)getenv('FOTOAPP_MYSQL_DATABASE'), 'fotoapp_test_') !== 0) {
    throw new RuntimeException('Nur eine explizite Testdatenbank verwenden.');
}

require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/Database.php';
define('FotoApp\APP_DATA', sys_get_temp_dir());
define('FotoApp\APP_DB', sys_get_temp_dir() . '/unused-fotoapp.sqlite');

$target = MySqlConnection::connect();
if ((int)$target->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() !== 0) {
    throw new RuntimeException('Testdatenbank ist nicht leer.');
}
$target->exec((string)file_get_contents(__DIR__ . '/../database/mysql.sql'));

$snapshot = tempnam(sys_get_temp_dir(), 'fotoapp-sqlite-');
if ($snapshot === false) {
    throw new RuntimeException('SQLite-Testdatei konnte nicht erstellt werden.');
}

try {
    $source = new PDO('sqlite:' . $snapshot);
    $source->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $source->exec((string)file_get_contents(__DIR__ . '/../database/schema.sql'));
    $hash = password_hash('test-password', PASSWORD_DEFAULT);
    $insert = $source->prepare('INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([42, 'test-user', $hash, 'admin', 1, '2026-01-01', '2026-01-01']);
    $insert = null;
    $source = null;

    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/import-sqlite-users.php') . ' ' . escapeshellarg($snapshot);
    exec($command . ' 2>&1', $output, $status);
    if ($status !== 0) {
        throw new RuntimeException('Import fehlgeschlagen: ' . implode("\n", $output));
    }

    putenv('FOTOAPP_DB_DRIVER=mysql');
    $db = Database::instance();
    $user = $db->findUserById(42);
    if (!$user || $user['username'] !== 'test-user' || !password_verify('test-password', $user['password_hash'])) {
        throw new RuntimeException('Benutzer-ID oder Passwort wurde nicht uebernommen.');
    }
    $db->updateUser(42, 'renamed', '', 'user');
    if (($db->findUserByUsername('renamed')['role'] ?? '') !== 'user') {
        throw new RuntimeException('MySQL-Benutzeraktualisierung fehlgeschlagen.');
    }
    $newId = $db->createUser('second-user', 'another-test-password', 'user');
    if ($newId <= 42) {
        throw new RuntimeException('MySQL-Auto-Increment wurde nicht uebernommen.');
    }
    $db->toggleUser($newId);
    if ((int)$db->findUserById($newId)['active'] !== 0) {
        throw new RuntimeException('MySQL-Benutzerdeaktivierung fehlgeschlagen.');
    }
    $db->deleteUser($newId);
    if ($db->findUserById($newId) !== null) {
        throw new RuntimeException('MySQL-Benutzerloeschung fehlgeschlagen.');
    }

    $output = [];
    exec($command . ' 2>&1', $output, $status);
    if ($status === 0 || count($db->allUsers()) !== 1 || $db->findUserById(42)['username'] !== 'renamed') {
        throw new RuntimeException('Import in eine nicht leere Tabelle wurde nicht sicher abgelehnt.');
    }

    $db->deleteUser(42);
    $source = new PDO('sqlite:' . $snapshot);
    $source->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $insert = $source->prepare('INSERT INTO users (username, password_hash, role, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
    $insert->execute([str_repeat('x', 220), $hash, 'user', 1, '2026-01-01', '2026-01-01']);
    $insert = null;
    $source = null;
    $output = [];
    exec($command . ' 2>&1', $output, $status);
    if ($status === 0 || $db->allUsers() !== []) {
        throw new RuntimeException('Fehlgeschlagener Import wurde nicht vollstaendig zurueckgerollt.');
    }
    echo "MySqlUsersTest erfolgreich\n";
} finally {
    unlink($snapshot);
}
