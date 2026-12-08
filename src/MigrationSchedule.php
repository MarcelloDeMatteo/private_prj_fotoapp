<?php
declare(strict_types=1);

namespace FotoApp;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class MigrationSchedule
{
    public static function settings(array $config): array
    {
        $type = (string)($config['schedule_type'] ?? 'daily');
        $time = (string)($config['schedule_time'] ?? '02:00');
        $date = (string)($config['schedule_date'] ?? '');
        if (!in_array($type, ['daily', 'once'], true) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
            throw new RuntimeException('Bitte eine gueltige Zeitplanung und Uhrzeit angeben.');
        }
        if ($type === 'once') {
            self::dateTime($date, $time);
        }
        return ['schedule_type' => $type, 'schedule_time' => $time, 'schedule_date' => $type === 'once' ? $date : ''];
    }

    public static function dateTime(string $date, string $time): DateTimeImmutable
    {
        $value = $date . ' ' . $time;
        $result = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new DateTimeZone('Europe/Zurich'));
        if ($result === false || $result->format('Y-m-d H:i') !== $value) {
            throw new RuntimeException('Bitte ein gueltiges Datum und eine gueltige Schweizer Uhrzeit angeben.');
        }
        return $result;
    }

    public static function dueKey(array $config, DateTimeImmutable $now): ?string
    {
        if (empty($config['enabled'])) {
            return null;
        }
        $schedule = self::settings($config);
        $now = $now->setTimezone(new DateTimeZone('Europe/Zurich'));
        if ($schedule['schedule_type'] === 'once') {
            $planned = self::dateTime($schedule['schedule_date'], $schedule['schedule_time']);
            return $now >= $planned ? 'once:' . $schedule['schedule_date'] . 'T' . $schedule['schedule_time'] : null;
        }
        foreach ([$now->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')] as $date) {
            $value = $date . ' ' . $schedule['schedule_time'];
            $planned = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new DateTimeZone('Europe/Zurich'));
            if ($planned === false || $planned->format('Y-m-d H:i') !== $value) {
                continue;
            }
            $age = $now->getTimestamp() - $planned->getTimestamp();
            if ($age >= 0 && $age < 3600) {
                return 'daily:' . $date;
            }
        }
        return null;
    }

    public static function finalStartAllowed(array $config, DateTimeImmutable $now): bool
    {
        $schedule = self::settings($config);
        if ($schedule['schedule_type'] !== 'once') {
            return false;
        }
        $planned = self::dateTime($schedule['schedule_date'], $schedule['schedule_time']);
        $age = $now->getTimestamp() - $planned->getTimestamp();
        return $age >= 0 && $age < 3600;
    }
}
