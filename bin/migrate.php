<?php
declare(strict_types=1);

use FotoApp\MigrationConfig;
use FotoApp\MigrationCopy;
use FotoApp\MigrationSource;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/MigrationConfig.php';
require __DIR__ . '/../src/MigrationSchedule.php';
require __DIR__ . '/../src/MigrationSource.php';
require __DIR__ . '/../src/MigrationCopy.php';

date_default_timezone_set('Europe/Zurich');
$mode = $argv[1] ?? '';
if (!in_array($mode, ['--test', '--scheduled'], true)) {
    fwrite(STDERR, "Aufruf: php bin/migrate.php --test|--scheduled\n");
    exit(1);
}
$test = $mode === '--test';
$statusPath = FotoApp\APP_DATA . ($test ? '/migration-test-status.json' : '/migration-status.json');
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
        $request = FotoApp\APP_DATA . '/migration-test.request';
        if (is_file($request) && !unlink($request)) {
            throw new RuntimeException('Testauftrag konnte nicht entfernt werden.');
        }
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
    $status = ['date' => date('Y-m-d'), 'started_at' => date('c'), 'state' => 'running', 'result' => ['copied' => 0, 'unchanged' => 0, 'bytes' => 0]];
    if ($scheduleKey !== null) {
        $status['schedule_key'] = $scheduleKey;
    }
    migrationStatus($statusPath, $status);
    $started = true;
    $base = FotoApp\APP_STORAGE . '/migration';
    if (is_link($base) || (!is_dir($base) && !mkdir($base, 0700, true))) {
        throw new RuntimeException('Migrationsverzeichnis konnte nicht sicher erstellt werden.');
    }
    $source = new MigrationSource($config);
    $stage = $base . ($test ? '/test' : '/full');
    $lastProgress = 0;
    $copy = new MigrationCopy($source, $stage, static function (array $result) use (&$status, &$lastProgress, $statusPath): void {
        if (time() - $lastProgress >= 5) {
            $status['result'] = $result;
            $status['updated_at'] = date('c');
            migrationStatus($statusPath, $status);
            $lastProgress = time();
        }
    });
    $result = $copy->run($config, $test);
    $status['state'] = 'completed';
    $status['finished_at'] = date('c');
    $status['result'] = $result;
    $status['notice'] = 'Dateikopie abgeschlossen; kein konsistenter Live-Snapshot und keine Abschaltfreigabe.';
    migrationStatus($statusPath, $status);
    echo json_encode($status, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    $message = $password === '' ? $error->getMessage() : str_replace($password, '[redacted]', $error->getMessage());
    error_log('Migration fehlgeschlagen: ' . $message);
    if ($started) {
        try {
            $failedStatus = ['date' => date('Y-m-d'), 'finished_at' => date('c'), 'state' => 'failed', 'error' => $message];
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
