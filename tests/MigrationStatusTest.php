<?php
declare(strict_types=1);

use FotoApp\MigrationStatus;

require __DIR__ . '/../src/MigrationStatus.php';

$dir = sys_get_temp_dir() . '/fotoapp-status-' . bin2hex(random_bytes(8));
if (!mkdir($dir)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
try {
    if (MigrationStatus::read($dir) !== []) {
        throw new RuntimeException('Nicht vorhandener Status wurde angezeigt.');
    }
    file_put_contents($dir . '/migration-test-status.json', '{"state":"completed","result":{"copied":10}}');
    file_put_contents($dir . '/migration-status.json', '{"state":"failed","error":"Testfehler"}');
    $statuses = MigrationStatus::read($dir);
    if ($statuses['test']['state'] !== 'completed' || $statuses['test']['result']['copied'] !== 10
        || $statuses['full']['state'] !== 'failed' || $statuses['full']['error'] !== 'Testfehler') {
        throw new RuntimeException('Statusberichte wurden nicht korrekt gelesen.');
    }
    file_put_contents($dir . '/migration-test.request', 'request');
    $statuses = MigrationStatus::read($dir);
    if ($statuses['test']['state'] !== 'queued' || empty($statuses['test']['requested_at'])
        || isset($statuses['test']['result'])) {
        throw new RuntimeException('Neuer Auftrag wird nicht vor dem alten Ergebnis angezeigt.');
    }
    unlink($dir . '/migration-test.request');
    file_put_contents($dir . '/migration-test-status.json', '{invalid');
    if (MigrationStatus::read($dir)['test']['state'] !== 'invalid') {
        throw new RuntimeException('Ungueltiger Bericht wurde nicht angezeigt.');
    }
    echo "MigrationStatusTest erfolgreich\n";
} finally {
    foreach (['migration-test.request', 'migration-test-status.json', 'migration-status.json'] as $name) {
        if (is_file($dir . '/' . $name)) {
            unlink($dir . '/' . $name);
        }
    }
    rmdir($dir);
}
