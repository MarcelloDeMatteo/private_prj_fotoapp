<?php
declare(strict_types=1);

use FotoApp\MigrationConfig;

require __DIR__ . '/../src/MigrationConfig.php';

$dir = sys_get_temp_dir() . '/fotoapp-connection-' . bin2hex(random_bytes(8));
if (!mkdir($dir)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
define('FotoApp\APP_DATA', $dir);
try {
    $connection = ['protocol' => 'sftp', 'host' => 'source.example', 'port' => 22, 'username' => 'fixture',
        'password' => 'fixture-password', 'fingerprint' => ''];
    MigrationConfig::saveConnection($connection);
    $saved = MigrationConfig::load();
    if ($saved['password'] !== 'fixture-password' || $saved['fingerprint'] !== '' || !empty($saved['enabled'])
        || $saved['storage_path'] !== '' || $saved['uploads_path'] !== '') {
        throw new RuntimeException('Verbindung ohne Quellpfade wurde nicht korrekt gespeichert.');
    }
    try {
        MigrationConfig::connection($connection);
        throw new LogicException('SFTP ohne Fingerprint wurde zur Verbindung zugelassen.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Fingerprint')) {
            throw $error;
        }
    }
    $connection['password'] = '';
    $connection['fingerprint'] = 'SHA256:' . rtrim(base64_encode(str_repeat('a', 32)), '=');
    MigrationConfig::saveConnection($connection);
    if (MigrationConfig::connection($connection)['password'] !== 'fixture-password') {
        throw new RuntimeException('Gespeichertes Passwort wurde nicht wiederverwendet.');
    }
    $connection['host'] = 'other.example';
    try {
        MigrationConfig::saveConnection($connection);
        throw new LogicException('Passwort wurde bei anderem Server wiederverwendet.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Passwort erneut')) {
            throw $error;
        }
    }
    if (MigrationConfig::load()['host'] !== 'source.example') {
        throw new RuntimeException('Abgelehnte Aenderung wurde gespeichert.');
    }
    $saved = MigrationConfig::load();
    $saved['storage_path'] = '/old/storage';
    $saved['uploads_path'] = '/old/uploads';
    file_put_contents($dir . '/migration-config.json', json_encode($saved, JSON_THROW_ON_ERROR));
    $connection['password'] = 'new-fixture-password';
    MigrationConfig::saveConnection($connection);
    $saved = MigrationConfig::load();
    if ($saved['storage_path'] !== '' || $saved['uploads_path'] !== '') {
        throw new RuntimeException('Pfade des vorherigen Servers wurden nicht zurueckgesetzt.');
    }
    $connection['password'] = '0';
    MigrationConfig::saveConnection($connection);
    $connection['password'] = '';
    if (MigrationConfig::connection($connection)['password'] !== '0') {
        throw new RuntimeException('Passwort 0 wurde nicht wiederverwendet.');
    }
    $saved['enabled'] = true;
    file_put_contents($dir . '/migration-config.json', json_encode($saved, JSON_THROW_ON_ERROR));
    try {
        MigrationConfig::saveConnection($connection);
        throw new LogicException('Aktive Zeitplanung wurde unbestaetigt geaendert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Zeitplanung deaktivieren')) {
            throw $error;
        }
    }
    echo "MigrationConnectionTest erfolgreich\n";
} finally {
    if (is_file($dir . '/migration-config.json')) {
        unlink($dir . '/migration-config.json');
    }
    rmdir($dir);
}
