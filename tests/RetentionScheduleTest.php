<?php
declare(strict_types=1);

use FotoApp\RetentionSchedule;

require __DIR__ . '/../src/RetentionSchedule.php';

$zurich = new DateTimeZone('Europe/Zurich');
$now = static fn(string $value): DateTimeImmutable => new DateTimeImmutable($value, $zurich);
$oldSettings = ['enabled' => true, 'days' => 200];
if (!RetentionSchedule::due($oldSettings, $now('2026-12-09 03:00:30'))
    || RetentionSchedule::due($oldSettings, $now('2026-12-09 03:01:00'))) {
    throw new RuntimeException('Bestehende Einstellungen muessen um 03:00 Uhr laufen.');
}
$settings = ['enabled' => true, 'time' => '21:35'];
if (RetentionSchedule::due($settings, $now('2026-12-09 21:34:59'))
    || !RetentionSchedule::due($settings, $now('2026-12-09 21:35:00'))
    || RetentionSchedule::due($settings, $now('2026-12-09 21:36:00'))
    || RetentionSchedule::due(['enabled' => false, 'time' => '21:35'], $now('2026-12-09 21:35:00'))
    || !RetentionSchedule::due($settings, new DateTimeImmutable('2026-12-09 20:35:00 UTC'))) {
    throw new RuntimeException('Eingestellte Aufbewahrungszeit oder Zeitzone stimmt nicht.');
}
foreach (['25:00', '12:60', '', null, ['03:00']] as $invalid) {
    try {
        RetentionSchedule::time(['time' => $invalid]);
        throw new LogicException('Ungueltige Uhrzeit wurde akzeptiert.');
    } catch (RuntimeException $expected) {
    }
}
echo "RetentionScheduleTest erfolgreich\n";
