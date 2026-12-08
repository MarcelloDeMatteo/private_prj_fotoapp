<?php
declare(strict_types=1);

namespace FotoApp;

use RuntimeException;

final class MaintenanceGate
{
    public static function acquire(string $storage, bool $exclusive = false, int $waitSeconds = 0)
    {
        $lockPath = $storage . '/cutover.lock';
        $markerPath = $storage . '/cutover.json';
        if (is_link($storage) || is_link($lockPath) || is_link($markerPath) || !is_dir($storage)) {
            throw new RuntimeException('Wartungssperre ist nicht sicher verfuegbar.');
        }
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Wartungssperre konnte nicht geoeffnet werden.');
        }
        $deadline = microtime(true) + max(0, $waitSeconds);
        while (!flock($lock, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                throw new RuntimeException('Eine Datenuebernahme laeuft oder aktive Anfragen konnten nicht beendet werden.');
            }
            usleep(250000);
        }
        if (file_exists($markerPath) || is_link($markerPath)) {
            fclose($lock);
            throw new RuntimeException('Eine Datenuebernahme muss geprueft werden.');
        }
        return $lock;
    }
}
