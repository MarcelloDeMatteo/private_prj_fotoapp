<?php
declare(strict_types=1);

namespace FotoApp;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class RetentionSchedule
{
    public static function time(array $retention): string
    {
        $time = array_key_exists('time', $retention) ? $retention['time'] : '03:00';
        if (!is_string($time) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
            throw new RuntimeException('Bitte eine gueltige Uhrzeit fuer die Foto-Aufbewahrung angeben.');
        }
        return $time;
    }

    public static function due(array $retention, DateTimeImmutable $now): bool
    {
        $time = self::time($retention);
        return !empty($retention['enabled'])
            && $now->setTimezone(new DateTimeZone('Europe/Zurich'))->format('H:i') === $time;
    }
}
