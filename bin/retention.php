<?php
declare(strict_types=1);

use FotoApp\Config;
use FotoApp\MySqlConnection;
use FotoApp\PhotoRetention;

require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/Config.php';
require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MySqlManifestStore.php';
require __DIR__ . '/../src/PhotoRetention.php';
require __DIR__ . '/../src/MaintenanceGate.php';

date_default_timezone_set('Europe/Zurich');
$mode = $argv[1] ?? '';
if (!in_array($mode, ['--scheduled', '--preview'], true)) {
    fwrite(STDERR, "Aufruf: php bin/retention.php --preview|--scheduled\n");
    exit(1);
}
$statusPath = FotoApp\APP_DATA . '/retention-status.json';
$lock = null;
$cutoverLock = null;
$started = false;

function saveRetentionStatus(string $path, array $status): void
{
    $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    try {
        $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
            throw new RuntimeException('Aufbewahrungsbericht konnte nicht gespeichert werden.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

try {
    $cutoverLock = FotoApp\MaintenanceGate::acquire(FotoApp\APP_STORAGE);
    $lock = fopen(FotoApp\APP_STORAGE . '/maintenance.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Ein anderer Schreib- oder Wartungsvorgang laeuft.');
    }
    $config = Config::load();
    if ($mode === '--scheduled' && empty($config['retention']['enabled'])) {
        exit(0);
    }
    if ($mode === '--scheduled' && is_file($statusPath)) {
        $status = json_decode((string)file_get_contents($statusPath), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($status)) {
            throw new RuntimeException('Aufbewahrungsbericht ist ungueltig.');
        }
        if (($status['date'] ?? '') === date('Y-m-d')) {
            exit(0);
        }
    }
    if ($mode === '--scheduled') {
        saveRetentionStatus($statusPath, ['date' => date('Y-m-d'), 'started_at' => date('c'), 'state' => 'running']);
        $started = true;
    }
    if ((getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') !== 'mysql') {
        throw new RuntimeException('Die automatische Aufbewahrung benoetigt MySQL.');
    }
    $days = filter_var($config['retention']['days'] ?? null, FILTER_VALIDATE_INT);
    if ($days === false || $days === null || $days < 1 || $days > 36500) {
        throw new RuntimeException('Ungueltige Aufbewahrungsdauer.');
    }
    $service = new PhotoRetention(MySqlConnection::connect(), FotoApp\APP_UPLOADS, FotoApp\APP_STORAGE . '/retention-quarantine');
    $result = $service->run($days, $mode === '--preview');
    if ($mode === '--scheduled') {
        saveRetentionStatus($statusPath, ['date' => date('Y-m-d'), 'finished_at' => date('c'), 'state' => 'completed', 'result' => $result]);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    error_log('Aufbewahrung fehlgeschlagen: ' . $error->getMessage());
    if ($mode === '--scheduled' && $started) {
        try {
            saveRetentionStatus($statusPath, ['date' => date('Y-m-d'), 'finished_at' => date('c'), 'state' => 'failed', 'error' => $error->getMessage()]);
        } catch (Throwable $statusError) {
            error_log('Aufbewahrungsbericht fehlgeschlagen: ' . $statusError->getMessage());
        }
    }
    fwrite(STDERR, 'Aufbewahrung fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    if (is_resource($lock)) {
        fclose($lock);
    }
    if (is_resource($cutoverLock)) {
        fclose($cutoverLock);
    }
}
