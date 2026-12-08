<?php
declare(strict_types=1);

use FotoApp\MigrationConfig;
use FotoApp\MigrationSchedule;

require __DIR__ . '/../src/MigrationSchedule.php';
require __DIR__ . '/../src/MigrationConfig.php';

$timezone = new DateTimeZone('Europe/Zurich');
$now = static fn (string $value): DateTimeImmutable => new DateTimeImmutable($value, $timezone);
$daily = ['enabled' => true, 'schedule_type' => 'daily', 'schedule_time' => '23:45'];
if (MigrationSchedule::dueKey($daily, $now('2026-12-08 23:44:59')) !== null
    || MigrationSchedule::dueKey($daily, $now('2026-12-09 00:15:00')) !== 'daily:2026-12-08'
    || MigrationSchedule::dueKey($daily, $now('2026-12-09 00:45:00')) !== null
    || MigrationSchedule::dueKey(['enabled' => true], $now('2026-12-08 02:01:00')) !== 'daily:2026-12-08'
    || MigrationSchedule::dueKey(['enabled' => false], $now('2026-12-08 02:01:00')) !== null) {
    throw new RuntimeException('Taegliche Zeitplanung stimmt nicht.');
}
$once = ['enabled' => true, 'schedule_type' => 'once', 'schedule_time' => '06:20', 'schedule_date' => '2026-12-08'];
if (MigrationSchedule::dueKey($once, $now('2026-12-08 06:19:00')) !== null
    || MigrationSchedule::dueKey($once, $now('2026-12-10 12:00:00')) !== 'once:2026-12-08T06:20') {
    throw new RuntimeException('Einmalige Zeitplanung stimmt nicht.');
}
if (MigrationSchedule::finalStartAllowed($once, $now('2026-12-08 06:19:59'))
    || !MigrationSchedule::finalStartAllowed($once, $now('2026-12-08 07:19:59'))
    || MigrationSchedule::finalStartAllowed($once, $now('2026-12-08 07:20:00'))
    || MigrationSchedule::finalStartAllowed($daily, $now('2026-12-08 23:45:00'))) {
    throw new RuntimeException('Sicherheitsfenster fuer die finale Uebernahme stimmt nicht.');
}
if (MigrationSchedule::dueKey(['enabled' => true, 'schedule_type' => 'daily', 'schedule_time' => '02:30'], $now('2026-03-29 03:15:00')) !== null) {
    throw new RuntimeException('Nicht existierende Sommerzeit darf nicht gestartet werden.');
}
foreach ([
    ['schedule_type' => 'daily', 'schedule_time' => '25:00'],
    ['schedule_type' => 'once', 'schedule_time' => '02:30', 'schedule_date' => '2026-03-29'],
    ['schedule_type' => 'once', 'schedule_time' => '12:00', 'schedule_date' => '2026-02-30'],
] as $invalid) {
    try {
        MigrationSchedule::settings($invalid);
        throw new LogicException('Ungueltige Zeitplanung wurde akzeptiert.');
    } catch (RuntimeException $expected) {
    }
}

$dir = sys_get_temp_dir() . '/fotoapp-schedule-' . bin2hex(random_bytes(8));
if (!mkdir($dir)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
define('FotoApp\APP_DATA', $dir);
try {
    $input = ['protocol' => 'ftp', 'host' => 'localhost', 'port' => 21, 'username' => 'test', 'password' => 'test',
        'storage_path' => '/storage', 'uploads_path' => '/uploads', 'schedule_type' => 'once', 'schedule_time' => '00:00',
        'schedule_date' => '2000-01-01', 'enabled' => true];
    try {
        MigrationConfig::save($input);
        throw new LogicException('Einmalige Planung in der Vergangenheit wurde aktiviert.');
    } catch (RuntimeException $expected) {
    }
    $input['enabled'] = false;
    MigrationConfig::save($input);
    if (MigrationConfig::load()['schedule_type'] !== 'once') {
        throw new RuntimeException('Zeitplanung wurde nicht gespeichert.');
    }
    $future = new DateTimeImmutable('+2 days', $timezone);
    $input['schedule_date'] = $future->format('Y-m-d');
    $input['schedule_time'] = '12:00';
    $input['enabled'] = true;
    $input['final_cutover'] = true;
    try {
        MigrationConfig::save($input);
        throw new LogicException('Finale Uebernahme ohne bestaetigten Quellstopp wurde akzeptiert.');
    } catch (RuntimeException $expected) {
    }
    $input['source_stopped'] = true;
    try {
        MigrationConfig::save($input);
        throw new LogicException('Finale Uebernahme ohne bestaetigten Datenbanktyp wurde akzeptiert.');
    } catch (RuntimeException $expected) {
    }
    $input['source_backend_confirm'] = true;
    MigrationConfig::save($input);
    if (empty(MigrationConfig::load()['final_cutover'])) {
        throw new RuntimeException('Finale Uebernahme wurde nicht gespeichert.');
    }
} finally {
    if (is_file($dir . '/migration-config.json')) {
        unlink($dir . '/migration-config.json');
    }
    rmdir($dir);
}
echo "MigrationScheduleTest erfolgreich\n";
