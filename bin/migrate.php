<?php
declare(strict_types=1);

use FotoApp\MigrationConfig;
use FotoApp\MigrationCopy;
use FotoApp\MigrationSource;
use FotoApp\MigrationVerifier;
use FotoApp\MigrationPreflight;
use FotoApp\MigrationApply;
use FotoApp\MigrationPackage;
use FotoApp\MigrationTest;
use FotoApp\MySqlConnection;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/MigrationConfig.php';
require __DIR__ . '/../src/MigrationSchedule.php';
require __DIR__ . '/../src/MigrationSource.php';
require __DIR__ . '/../src/MigrationCopy.php';
require __DIR__ . '/../src/MigrationVerifier.php';
require __DIR__ . '/../src/MigrationPreflight.php';
require __DIR__ . '/../src/MigrationApply.php';
require __DIR__ . '/../src/MigrationPackage.php';
require __DIR__ . '/../src/MigrationTest.php';
require __DIR__ . '/../src/MaintenanceGate.php';
require __DIR__ . '/../src/MySqlConnection.php';
require __DIR__ . '/../src/MySqlManifestStore.php';

date_default_timezone_set('Europe/Zurich');
$mode = $argv[1] ?? '';
if (!in_array($mode, ['--test', '--scheduled', '--local-import'], true)) {
    fwrite(STDERR, "Aufruf: php bin/migrate.php --test|--scheduled|--local-import\n");
    exit(1);
}
$test = $mode === '--test';
$local = $mode === '--local-import';
$statusPath = FotoApp\APP_DATA . ($local ? '/migration-local-import-status.json' : ($test ? '/migration-test-status.json' : '/migration-status.json'));
$lock = null;
$started = false;
$password = '';
$scheduleKey = null;

function migrationStatus(string $path, array $status): void
{
    $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    try {
        $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
            throw new RuntimeException('Migrationsbericht konnte nicht gespeichert werden.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

try {
    $lock = fopen(FotoApp\APP_DATA . '/migration.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Eine Migration laeuft bereits.');
    }
    if ($test) {
        $status = ['date' => date('Y-m-d'), 'started_at' => date('c'), 'state' => 'running',
            'phase' => 'connecting', 'result' => ['copied' => 0, 'unchanged' => 0, 'bytes' => 0]];
        migrationStatus($statusPath, $status);
        $started = true;
        $request = FotoApp\APP_DATA . '/migration-test.request';
        if (is_file($request) && !unlink($request)) {
            throw new RuntimeException('Testauftrag konnte nicht entfernt werden.');
        }
    }
    if ($local) {
        $status = ['date' => date('Y-m-d'), 'started_at' => date('c'), 'state' => 'running', 'phase' => 'verifying'];
        migrationStatus($statusPath, $status);
        $started = true;
        $request = FotoApp\APP_DATA . '/migration-local-import.request';
        if (is_link($request) || !is_file($request)) {
            throw new RuntimeException('Bestaetigter lokaler Importauftrag fehlt.');
        }
        $content = file_get_contents($request);
        $confirmation = $content === false ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($confirmation) || ($confirmation['confirmed'] ?? null) !== true || !unlink($request)) {
            throw new RuntimeException('Lokaler Importauftrag ist ungueltig oder konnte nicht entfernt werden.');
        }
        if ((getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') !== 'mysql') {
            throw new RuntimeException('Die lokale Uebernahme benoetigt MySQL.');
        }
        $stage = FotoApp\APP_STORAGE . '/migration/local-import';
        $result = ['verified' => (new MigrationPackage($stage))->verify()];
        $preflight = new MigrationPreflight($stage, 'sqlite');
        $result['preflight'] = $preflight->inspect();
        $status['phase'] = 'importing';
        $status['result'] = $result;
        migrationStatus($statusPath, $status);
        $result['import'] = (new MigrationApply(FotoApp\APP_STORAGE, MySqlConnection::connect()))->run($stage, $preflight);
        $status['state'] = 'completed';
        $status['finished_at'] = date('c');
        $status['result'] = $result;
        $status['notice'] = 'Lokale Daten uebernommen. Bitte mit einem uebernommenen Benutzer anmelden und Daten pruefen.';
        migrationStatus($statusPath, $status);
        echo json_encode($status, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        return;
    }
    $config = MigrationConfig::load();
    $password = (string)($config['password'] ?? '');
    if (!$test && empty($config['enabled'])) {
        exit(0);
    }
    if (!$test) {
        $scheduleKey = FotoApp\MigrationSchedule::dueKey($config, new DateTimeImmutable('now'));
        if ($scheduleKey === null) {
            exit(0);
        }
    }
    if (!$test && is_file($statusPath)) {
        $previous = json_decode((string)file_get_contents($statusPath), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($previous)) {
            throw new RuntimeException('Migrationsbericht ist ungueltig.');
        }
        if (($previous['schedule_key'] ?? null) === $scheduleKey
            || (!isset($previous['schedule_key']) && str_starts_with($scheduleKey, 'daily:')
                && ($previous['date'] ?? '') === substr($scheduleKey, 6))) {
            exit(0);
        }
    }
    if (!$test) {
        $status = ['date' => date('Y-m-d'), 'started_at' => date('c'), 'state' => 'running',
            'phase' => 'connecting', 'result' => ['copied' => 0, 'unchanged' => 0, 'bytes' => 0]];
        if ($scheduleKey !== null) {
            $status['schedule_key'] = $scheduleKey;
        }
        migrationStatus($statusPath, $status);
        $started = true;
    }
    $final = !$test && !empty($config['final_cutover']);
    if ($final && ((getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') !== 'mysql'
        || !FotoApp\MigrationSchedule::finalStartAllowed($config, new DateTimeImmutable('now')))) {
        throw new RuntimeException('Finale Uebernahme benoetigt MySQL und einen einmaligen Termin, der hoechstens eine Stunde zurueckliegt.');
    }
    $base = FotoApp\APP_STORAGE . '/migration';
    if (is_link($base) || (!is_dir($base) && !mkdir($base, 0700, true))) {
        throw new RuntimeException('Migrationsverzeichnis konnte nicht sicher erstellt werden.');
    }
    $source = new MigrationSource($config);
    if ($test) {
        if ((getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') !== 'mysql') {
            throw new RuntimeException('Die Testuebernahme benoetigt MySQL.');
        }
        $lastProgress = 0;
        $runner = new MigrationTest([$source, 'entries'], [$source, 'stat'], [$source, 'download'],
            static function (array $event) use (&$status, &$lastProgress, $statusPath): void {
                $changedPhase = ($status['phase'] ?? '') !== $event['phase'];
                if ($changedPhase || time() - $lastProgress >= 5) {
                    $status['phase'] = $event['phase'];
                    if (isset($event['result'])) {
                        $status['result'] = $event['result'];
                    }
                    if (isset($event['scanned'], $event['scan_total'])) {
                        $status['scanned'] = $event['scanned'];
                        $status['scan_total'] = $event['scan_total'];
                    }
                    $status['updated_at'] = date('c');
                    migrationStatus($statusPath, $status);
                    $lastProgress = time();
                }
            }, FotoApp\APP_STORAGE, MySqlConnection::connect());
        $result = $runner->run($config);
        $status['state'] = 'completed';
        $status['finished_at'] = date('c');
        $status['result'] = $result;
        $status['notice'] = 'Testauftraege uebernommen; keine vollstaendige Migration und keine Abschaltfreigabe.';
        migrationStatus($statusPath, $status);
        echo json_encode($status, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        return;
    }
    $status['phase'] = 'counting';
    $status['updated_at'] = date('c');
    migrationStatus($statusPath, $status);
    $stage = $base . ($final ? '/final-' . bin2hex(random_bytes(8)) : '/full');
    $lastProgress = 0;
    $total = null;
    $copy = new MigrationCopy($source, $stage, static function (array $result) use (&$status, &$lastProgress, &$total, $statusPath): void {
        if (time() - $lastProgress >= 5) {
            $status['result'] = $total === null ? $result : $result + ['total' => $total];
            $status['updated_at'] = date('c');
            migrationStatus($statusPath, $status);
            $lastProgress = time();
        }
    });
    $total = $copy->countFiles($config, $test);
    $status['phase'] = 'copying';
    $status['result'] = ['copied' => 0, 'unchanged' => 0, 'bytes' => 0, 'total' => $total];
    $status['updated_at'] = date('c');
    migrationStatus($statusPath, $status);
    $lastProgress = 0;
    $result = $copy->run($config, $test) + ['total' => $total];
    if ($final) {
        $status['phase'] = 'verifying';
        $status['result'] = $result;
        migrationStatus($statusPath, $status);
        $lastProgress = 0;
        $verifier = new MigrationVerifier([$source, 'entries'], [$source, 'stat'], [$source, 'download'],
            static function (int $verified) use (&$status, &$lastProgress, $statusPath): void {
                if (time() - $lastProgress >= 5) {
                    $status['verified'] = $verified;
                    $status['updated_at'] = date('c');
                    migrationStatus($statusPath, $status);
                    $lastProgress = time();
                }
            });
        $result['verified'] = $verifier->verify($config, $stage);
        $preflight = new MigrationPreflight($stage, (string)($config['user_source'] ?? 'auto'));
        $result['preflight'] = $preflight->inspect();
        $status['phase'] = 'importing';
        $status['result'] = $result;
        migrationStatus($statusPath, $status);
        $result['import'] = (new MigrationApply(FotoApp\APP_STORAGE, MySqlConnection::connect()))->run($stage, $preflight);
    }
    $status['state'] = 'completed';
    $status['finished_at'] = date('c');
    $status['result'] = $result;
    $status['notice'] = $final
        ? 'Uebernahme abgeschlossen. Alte App bis zur manuellen Abschlusspruefung gestoppt lassen.'
        : 'Dateikopie abgeschlossen; kein konsistenter Live-Snapshot und keine Abschaltfreigabe.';
    migrationStatus($statusPath, $status);
    echo json_encode($status, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    $message = $password === '' ? $error->getMessage() : str_replace($password, '[redacted]', $error->getMessage());
    error_log('Migration fehlgeschlagen: ' . $message);
    if ($started) {
        try {
            $failedStatus = $status;
            $failedStatus['finished_at'] = date('c');
            $failedStatus['state'] = 'failed';
            $failedStatus['error'] = $message;
            if ($scheduleKey !== null) {
                $failedStatus['schedule_key'] = $scheduleKey;
            }
            migrationStatus($statusPath, $failedStatus);
        } catch (Throwable $statusError) {
            error_log('Migrationsbericht fehlgeschlagen: ' . $statusError->getMessage());
        }
    }
    fwrite(STDERR, 'Migration fehlgeschlagen: ' . $message . "\n");
    exit(1);
} finally {
    if (is_resource($lock)) {
        fclose($lock);
    }
}
