<?php
declare(strict_types=1);

namespace FotoApp;

use RuntimeException;

final class MigrationVerifier
{
    private int $verified = 0;

    public function __construct(
        private $entries,
        private $stat,
        private $download,
        private $progress
    ) {
    }

    public function verify(array $config, string $stage): int
    {
        $this->verified = 0;
        $root = ($this->entries)((string)$config['storage_path']);
        $expected = ['data', 'manifests', 'app.sqlite'];
        foreach (['app.sqlite-wal', 'app.sqlite-shm'] as $name) {
            if (isset($root[$name])) {
                $expected[] = $name;
            }
        }
        $this->checkLocalEntries($stage . '/storage', $expected);
        foreach (['app.sqlite', 'app.sqlite-wal', 'app.sqlite-shm'] as $name) {
            if (in_array($name, $expected, true)) {
                if (($root[$name]['type'] ?? '') !== 'file') {
                    throw new RuntimeException('Ungueltige SQLite-Datei in der Quelle: ' . $name);
                }
                $this->file($this->join((string)$config['storage_path'], $name), $stage . '/storage/' . $name);
            }
        }
        foreach (['data', 'manifests'] as $name) {
            if (($root[$name]['type'] ?? '') !== 'dir') {
                throw new RuntimeException('Quellverzeichnis fehlt: ' . $name);
            }
            $this->tree($this->join((string)$config['storage_path'], $name), $stage . '/storage/' . $name, 0);
        }
        $this->tree((string)$config['uploads_path'], $stage . '/uploads', 0);
        return $this->verified;
    }

    private function tree(string $remote, string $local, int $depth): void
    {
        if ($depth > 32) {
            throw new RuntimeException('Maximale Verzeichnistiefe bei der Inhaltspruefung ueberschritten.');
        }
        $entries = ($this->entries)($remote);
        $names = array_map('strval', array_keys($entries));
        $this->checkLocalEntries($local, $names);
        foreach ($entries as $name => $entry) {
            $name = (string)$name;
            if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/')
                || str_contains($name, '\\') || preg_match('/[\x00-\x1f]/', $name)) {
                throw new RuntimeException('Ungueltiger Dateiname bei der Inhaltspruefung.');
            }
            $source = $this->join($remote, $name);
            $target = $local . '/' . $name;
            if (($entry['type'] ?? '') === 'dir') {
                $this->tree($source, $target, $depth + 1);
            } elseif (($entry['type'] ?? '') === 'file') {
                $this->file($source, $target);
            } else {
                throw new RuntimeException('Nicht unterstuetzter Quelldateityp: ' . $source);
            }
        }
    }

    private function file(string $remote, string $local): void
    {
        if (is_link($local) || !is_file($local)) {
            throw new RuntimeException('Datei fehlt bei der Inhaltspruefung: ' . $local);
        }
        $before = ($this->stat)($remote);
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('Temporaere Pruefdatei konnte nicht erstellt werden.');
        }
        try {
            ($this->download)($remote, $stream);
            $size = ftell($stream);
            if ($size === false || $size !== $before['size'] || !rewind($stream)) {
                throw new RuntimeException('Quelldatei konnte nicht vollstaendig geprueft werden: ' . $remote);
            }
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $stream) !== $size) {
                throw new RuntimeException('Quelldatei konnte nicht vollstaendig gehasht werden: ' . $remote);
            }
            $sourceHash = hash_final($hash);
            $after = ($this->stat)($remote);
            $targetHash = hash_file('sha256', $local);
            if ($before !== $after || $targetHash === false || !hash_equals($sourceHash, $targetHash)) {
                throw new RuntimeException('Datei stimmt bei der Inhaltspruefung nicht ueberein: ' . $remote);
            }
            $this->verified++;
            ($this->progress)($this->verified);
        } finally {
            fclose($stream);
        }
    }

    private function checkLocalEntries(string $path, array $expected): void
    {
        if (is_link($path) || !is_dir($path)) {
            throw new RuntimeException('Pruefverzeichnis fehlt: ' . $path);
        }
        $actual = scandir($path);
        if ($actual === false) {
            throw new RuntimeException('Pruefverzeichnis nicht lesbar: ' . $path);
        }
        $actual = array_values(array_diff($actual, ['.', '..']));
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new RuntimeException('Quell- und Zielverzeichnis stimmen nicht ueberein: ' . $path);
        }
    }

    private function join(string $parent, string $name): string
    {
        return rtrim($parent, '/') . '/' . $name;
    }
}
