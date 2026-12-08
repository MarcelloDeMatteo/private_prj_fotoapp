<?php
declare(strict_types=1);

namespace FotoApp;

use RuntimeException;

final class LocalImportRequest
{
    public static function enqueue(string $storage): void
    {
        $package = $storage . '/migration/local-import';
        if (is_link($storage . '/migration') || is_link($package) || is_link($package . '/package.json')
            || !is_file($package . '/package.json')) {
            throw new RuntimeException('Das lokale Exportpaket wurde noch nicht ins Importverzeichnis kopiert.');
        }
        $data = $storage . '/data';
        $lockPath = $data . '/migration.lock';
        $request = $data . '/migration-local-import.request';
        if (is_link($lockPath) || is_link($request)) {
            throw new RuntimeException('Unsicherer Pfad fuer den lokalen Importauftrag.');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Eine Migration laeuft bereits.');
        }
        try {
            if (file_exists($request) || is_link($request)) {
                throw new RuntimeException('Ein lokaler Importauftrag besteht bereits.');
            }
            $oldMask = umask(0077);
            try {
                $stream = fopen($request, 'xb');
            } finally {
                umask($oldMask);
            }
            if ($stream === false) {
                throw new RuntimeException('Ein lokaler Importauftrag besteht bereits oder konnte nicht gespeichert werden.');
            }
            try {
                $content = '{"confirmed":true}';
                if (!chmod($request, 0600) || fwrite($stream, $content) !== strlen($content) || !fflush($stream)) {
                    throw new RuntimeException('Lokaler Importauftrag konnte nicht vollstaendig gespeichert werden.');
                }
            } catch (\Throwable $error) {
                fclose($stream);
                if (!unlink($request)) {
                    error_log('Unvollstaendiger Importauftrag konnte nicht entfernt werden.');
                }
                throw $error;
            }
            fclose($stream);
        } finally {
            fclose($lock);
        }
    }
}
