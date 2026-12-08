<?php
declare(strict_types=1);

use FotoApp\LocalExport;
use FotoApp\MySqlConnection;

require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/MaintenanceGate.php';
require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MigrationPreflight.php';
require __DIR__ . '/../src/MigrationPackage.php';
require __DIR__ . '/../src/LocalExport.php';

if (($argv[1] ?? '') !== '--confirm-stopped' || $argc !== 2) {
    fwrite(STDERR, "App und Scheduler anhalten; dann php bin/export-local.php --confirm-stopped ausfuehren.\n");
    exit(1);
}
if ((getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') !== 'mysql') {
    fwrite(STDERR, "Der lokale Export benoetigt MySQL.\n");
    exit(1);
}
try {
    $result = (new LocalExport(FotoApp\APP_STORAGE, MySqlConnection::connect(), __DIR__ . '/../database/schema.sql'))->run();
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    error_log('Lokaler Export fehlgeschlagen: ' . $error->getMessage());
    fwrite(STDERR, 'Lokaler Export fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
