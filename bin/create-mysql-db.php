<?php
declare(strict_types=1);

use FotoApp\MySqlConnection;

require __DIR__ . '/../src/MySqlConnection.php';

$name = getenv('FOTOAPP_MYSQL_DATABASE');
if ($name === false || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name)) {
    fwrite(STDERR, "FOTOAPP_MYSQL_DATABASE muss aus 1 bis 64 Buchstaben, Ziffern oder Unterstrichen bestehen.\n");
    exit(1);
}

try {
    $schema = file_get_contents(__DIR__ . '/../database/mysql.sql');
    if ($schema === false) {
        throw new RuntimeException('MySQL-Schema konnte nicht gelesen werden.');
    }
    $pdo = MySqlConnection::connect(false);
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
    $pdo->exec('USE `' . $name . '`');
    foreach (explode(';', $schema) as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }
    echo "Datenbank und Tabellen erstellt: {$name}\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Datenbankeinrichtung fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
