<?php
declare(strict_types=1);

namespace FotoApp;

use RuntimeException;

final class MigrationCopy
{
    private array $result = ['copied' => 0, 'unchanged' => 0, 'bytes' => 0];

    public function __construct(private MigrationSource $source, private string $stage, private $progress)
    {
    }

    public function run(array $config, bool $test): array
    {
        $this->directory($this->stage);
        $storage = (string)$config['storage_path'];
        $root = $this->source->entries($storage);
        if (($root['app.sqlite']['type'] ?? '') !== 'file' || ($root['data']['type'] ?? '') !== 'dir' || ($root['manifests']['type'] ?? '') !== 'dir') {
            throw new RuntimeException('Quellverzeichnis muss app.sqlite sowie data und manifests enthalten.');
        }
        $this->directory($this->stage . '/storage');
        foreach (['app.sqlite', 'app.sqlite-wal', 'app.sqlite-shm'] as $name) {
            if (isset($root[$name])) {
                if ($root[$name]['type'] !== 'file') {
                    throw new RuntimeException('SQLite-Datei ist keine regulaere Datei: ' . $name);
                }
                $this->copyFile($this->join($storage, $name), $this->stage . '/storage/' . $name);
            }
        }
        foreach (['data', 'manifests'] as $name) {
            $count = 0;
            $this->tree($this->join($storage, $name), $this->stage . '/storage/' . $name, $count, $test ? 3 : null, 0);
        }
        $count = 0;
        $this->tree((string)$config['uploads_path'], $this->stage . '/uploads', $count, $test ? 3 : null, 0);
        return $this->result;
    }

    private function tree(string $remote, string $local, int &$count, ?int $limit, int $depth): void
    {
        if ($depth > 32) {
            throw new RuntimeException('Maximale Verzeichnistiefe ueberschritten: ' . $remote);
        }
        $this->directory($local);
        $entries = $this->source->entries($remote);
        ksort($entries, SORT_STRING);
        foreach ($entries as $name => $entry) {
            $name = (string)$name;
            if ($limit !== null && $count >= $limit) {
                break;
            }
            if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1f]/', $name)) {
                throw new RuntimeException('Ungueltiger Dateiname im Quellverzeichnis.');
            }
            $remotePath = $this->join($remote, $name);
            $localPath = $local . '/' . $name;
            if ($entry['type'] === 'dir') {
                $this->tree($remotePath, $localPath, $count, $limit, $depth + 1);
            } elseif ($entry['type'] === 'file') {
                $this->copyFile($remotePath, $localPath);
                $count++;
            } else {
                throw new RuntimeException('Nicht unterstuetzter Dateityp im Quellverzeichnis: ' . $remotePath);
            }
        }
    }

    private function copyFile(string $remote, string $local): void
    {
        if (is_link($local)) {
            throw new RuntimeException('Symbolischer Link im Migrationsziel: ' . $local);
        }
        $before = $this->source->stat($remote);
        if (is_file($local) && filesize($local) === $before['size'] && filemtime($local) === $before['mtime']) {
            $this->result['unchanged']++;
            ($this->progress)($this->result);
            return;
        }
        $temporary = $local . '.part-' . bin2hex(random_bytes(6));
        $stream = fopen($temporary, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Migrationsdatei konnte nicht erstellt werden: ' . $local);
        }
        try {
            $this->source->download($remote, $stream);
            if (!fflush($stream)) {
                throw new RuntimeException('Migrationsdatei konnte nicht geschrieben werden: ' . $local);
            }
            fclose($stream);
            $stream = null;
            $after = $this->source->stat($remote);
            if ($before !== $after || filesize($temporary) !== $before['size']) {
                throw new RuntimeException('Quelldatei hat sich waehrend der Uebertragung geaendert: ' . $remote);
            }
            if (!touch($temporary, $before['mtime']) || !rename($temporary, $local)) {
                throw new RuntimeException('Migrationsdatei konnte nicht uebernommen werden: ' . $local);
            }
            $this->result['copied']++;
            $this->result['bytes'] += $before['size'];
            ($this->progress)($this->result);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function directory(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Symbolischer Link im Migrationsziel: ' . $path);
        }
        if (!is_dir($path) && !mkdir($path, 0700, true)) {
            throw new RuntimeException('Migrationsverzeichnis konnte nicht erstellt werden: ' . $path);
        }
    }

    private function join(string $parent, string $name): string
    {
        return rtrim($parent, '/') . '/' . $name;
    }
}
