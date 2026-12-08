<?php
declare(strict_types=1);

use FotoApp\MySqlConnection;

require __DIR__ . '/../src/MySqlConnection.php';

if ($argc !== 2 || !is_file($argv[1])) {
    fwrite(STDERR, "Aufruf: php bin/import-sqlite-users.php <sqlite-snapshot>\n");
    exit(1);
}

try {
    $source = new PDO('sqlite:' . $argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $source->exec('PRAGMA query_only = ON');
    $source->beginTransaction();
    if ($source->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
        throw new RuntimeException('SQLite-Integritaetspruefung fehlgeschlagen.');
    }
    $users = $source->query('SELECT id, username, password_hash, role, active, created_at, updated_at FROM users');
    $target = MySqlConnection::connect();
    $target->beginTransaction();
    if ((int)$target->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
        throw new RuntimeException('Die MySQL-Benutzertabelle ist nicht leer; Import abgebrochen.');
    }
    $insert = $target->prepare('INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (:id, :username, :password_hash, :role, :active, :created_at, :updated_at)');
    $count = 0;
    while ($user = $users->fetch()) {
        $insert->execute($user);
        $count++;
    }
    $source->commit();
    $target->commit();
    echo "Importierte Benutzer: {$count}\n";
} catch (Throwable $error) {
    if (isset($target) && $target->inTransaction()) {
        $target->rollBack();
    }
    if (isset($source) && $source->inTransaction()) {
        $source->rollBack();
    }
    fwrite(STDERR, 'Import fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
