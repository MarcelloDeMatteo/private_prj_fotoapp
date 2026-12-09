<?php
declare(strict_types=1);

use FotoApp\MigrationSource;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/MigrationSource.php';

$warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
    if (error_reporting() & $severity) {
        $warnings[] = $message;
    }
    return true;
});
try {
    try {
        new MigrationSource([
            'protocol' => 'ftp',
            'host' => 'nonexistent.invalid',
            'port' => 21,
            'username' => 'fixture',
            'password' => 'fixture-password',
        ]);
        throw new RuntimeException('Verbindung zu ungueltigem Host wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'FTP-Verbindung fehlgeschlagen')) {
            throw $error;
        }
    }
    if ($warnings !== []) {
        throw new RuntimeException('FTP-Warnungen duerfen die JSON-Antwort nicht verunreinigen.');
    }
    echo "MigrationSourceFailureTest erfolgreich\n";
} finally {
    restore_error_handler();
}
