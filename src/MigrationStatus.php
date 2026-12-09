<?php
declare(strict_types=1);

namespace FotoApp;

final class MigrationStatus
{
    public static function read(string $data): array
    {
        $statuses = [];
        foreach (['local' => 'migration-local-import-status.json', 'test' => 'migration-test-status.json', 'full' => 'migration-status.json'] as $type => $file) {
            $path = $data . '/' . $file;
            if (is_file($path)) {
                $content = @file_get_contents($path);
                $status = $content === false ? null : json_decode($content, true);
                if ($content === false || !is_array($status) || !is_string($status['state'] ?? null)) {
                    error_log('Migrationsstatus nicht lesbar oder ungueltig: ' . $path);
                }
                $statuses[$type] = is_array($status) && is_string($status['state'] ?? null)
                    ? $status : ['state' => 'invalid', 'error' => 'Statusbericht ist nicht lesbar oder ungueltig.'];
            }
        }
        foreach (['test' => 'migration-test.request', 'local' => 'migration-local-import.request'] as $type => $file) {
            $path = $data . '/' . $file;
            if (is_file($path)) {
                $time = @filemtime($path);
                $statuses[$type] = ['state' => 'queued'];
                if ($time !== false) {
                    $statuses[$type]['requested_at'] = date('c', $time);
                }
            }
        }
        return $statuses;
    }
}
