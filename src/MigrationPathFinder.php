<?php
declare(strict_types=1);

namespace FotoApp;

use RuntimeException;

final class MigrationPathFinder
{
    public function __construct(private $entries)
    {
    }

    public function browse(string $path): array
    {
        $path = MigrationConfig::path($path);
        $items = ($this->entries)($path);
        $directories = [];
        foreach ($items as $name => $item) {
            $name = (string)$name;
            if (($item['type'] ?? '') !== 'dir' || $name === '' || $name === '.' || $name === '..'
                || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1f]/', $name)) {
                continue;
            }
            $directories[] = $name;
        }
        sort($directories, SORT_STRING);
        return ['path' => $path, 'directories' => array_slice($directories, 0, 1000), 'limited' => count($directories) > 1000];
    }

    public function find(string $root): array
    {
        $root = MigrationConfig::path($root);
        $queue = [[$root, 0]];
        $candidates = [];
        $searched = 0;
        $skipped = 0;
        while ($queue !== [] && $searched < 100) {
            [$path, $depth] = array_shift($queue);
            $searched++;
            try {
                $items = ($this->entries)($path);
            } catch (RuntimeException $error) {
                if ($searched === 1) {
                    throw $error;
                }
                $skipped++;
                continue;
            }
            if (basename($path) === 'storage') {
                if (($items['app.sqlite']['type'] ?? '') === 'file'
                    && ($items['data']['type'] ?? '') === 'dir'
                    && ($items['manifests']['type'] ?? '') === 'dir') {
                    $candidates[] = [
                        'storage_path' => $path,
                        'uploads_path' => ($items['uploads']['type'] ?? '') === 'dir' ? $path . '/uploads' : '',
                    ];
                }
                continue;
            }
            ksort($items, SORT_STRING);
            foreach ($items as $name => $item) {
                $name = (string)$name;
                if (($item['type'] ?? '') !== 'dir' || $name === '' || $name[0] === '.'
                    || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1f]/', $name)) {
                    continue;
                }
                if ($name !== 'storage' && ($depth >= 2 || in_array($name, ['uploads', 'vendor', 'node_modules', 'logs'], true))) {
                    continue;
                }
                $queue[] = [rtrim($path, '/') . '/' . $name, $depth + 1];
            }
        }
        return ['candidates' => $candidates, 'skipped' => $skipped, 'limited' => $queue !== []];
    }
}
