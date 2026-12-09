<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Zurich');
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/Config.php';
require __DIR__ . '/../src/MigrationConfig.php';
require __DIR__ . '/../src/MigrationSchedule.php';
require __DIR__ . '/../src/RetentionSchedule.php';
$mode = $argv[1] ?? 'retention';
if (!in_array($mode, ['retention', 'migration'], true)) {
    fwrite(STDERR, "Unbekannter Scheduler-Modus.\n");
    exit(1);
}
$lastAttempt = '';
while (true) {
    $today = date('Y-m-d');
    $testRequested = $mode === 'migration' && is_file(__DIR__ . '/../storage/data/migration-test.request');
    $localRequested = $mode === 'migration' && is_file(__DIR__ . '/../storage/data/migration-local-import.request');
    $scheduleKey = $today;
    if ($mode === 'migration') {
        if (!$localRequested && !$testRequested) {
            try {
                $scheduleKey = \FotoApp\MigrationSchedule::dueKey(\FotoApp\MigrationConfig::load(), new DateTimeImmutable('now'));
            } catch (Throwable $error) {
                error_log('Migrationszeitplan ungueltig: ' . $error->getMessage());
                sleep(20);
                continue;
            }
            $scheduled = $scheduleKey !== null && $lastAttempt !== $scheduleKey;
        } else {
            $scheduled = false;
        }
    } else {
        try {
            $config = \FotoApp\Config::load();
            if (!is_array($config['retention'])) {
                throw new RuntimeException('Aufbewahrungseinstellungen sind ungueltig.');
            }
            $scheduled = \FotoApp\RetentionSchedule::due($config['retention'], new DateTimeImmutable('now'))
                && $lastAttempt !== $today;
        } catch (RuntimeException $error) {
            error_log('Aufbewahrungszeitplan ungueltig: ' . $error->getMessage());
            sleep(20);
            continue;
        }
    }
    if ($localRequested || $testRequested || $scheduled) {
        $script = $mode === 'migration' ? 'migrate.php' : 'retention.php';
        $argument = $localRequested ? '--local-import' : ($testRequested ? '--test' : '--scheduled');
        $process = proc_open([PHP_BINARY, __DIR__ . '/' . $script, $argument], [STDIN, STDOUT, STDERR], $pipes);
        if (!is_resource($process)) {
            error_log('Wartungsauftrag konnte nicht gestartet werden.');
        } elseif (proc_close($process) !== 0) {
            error_log('Wartungsauftrag fehlgeschlagen.');
        } elseif (!$testRequested && !$localRequested) {
            $lastAttempt = $scheduleKey;
        }
    }
    sleep(20);
}
