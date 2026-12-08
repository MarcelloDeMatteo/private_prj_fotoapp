<?php
declare(strict_types=1);

namespace FotoApp;

use DirectoryIterator;
use PDO;
use RuntimeException;

final class LocalExport
{
    public function __construct(private string $storage, private PDO $source, private string $sqliteSchema)
    {
    }

    public function run(): array
    {
        $lock = MaintenanceGate::acquire($this->storage, true, 60);
        $exports = $this->storage . '/exports';
        $root = $exports . '/export-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6));
        $sqlite = null;
        $oldMask = umask(0077);
        try {
            if (is_link($exports) || (!is_dir($exports) && !mkdir($exports, 0700, true))
                || !mkdir($root, 0700) || !mkdir($root . '/storage', 0700)
                || !mkdir($root . '/storage/data', 0700) || !mkdir($root . '/storage/manifests', 0700)
                || !mkdir($root . '/uploads', 0700)) {
                throw new RuntimeException('Exportverzeichnis konnte nicht erstellt werden.');
            }
            $schema = file_get_contents($this->sqliteSchema);
            if ($schema === false) {
                throw new RuntimeException('SQLite-Schema ist nicht lesbar.');
            }
            $sqlite = new PDO('sqlite:' . $root . '/storage/app.sqlite', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $sqlite->exec($schema);
            $sqlite->beginTransaction();
            $this->source->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->source->beginTransaction();
            $insert = $sqlite->prepare('INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (:id, :username, :password_hash, :role, :active, :created_at, :updated_at)');
            $rows = $this->source->query('SELECT id, username, password_hash, role, active, created_at, updated_at FROM users');
            while ($user = $rows->fetch(PDO::FETCH_ASSOC)) {
                $insert->execute($user);
            }
            $rows->closeCursor();
            $insert = null;
            $sqlite->commit();
            $sqlite = null;
            $this->source->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            try {
                $rows = $this->source->query('SELECT payload FROM manifests');
                while (($payload = $rows->fetchColumn()) !== false) {
                    $manifest = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($manifest) || !is_string($manifest['manifest_id'] ?? null) || $manifest['manifest_id'] === '') {
                        throw new RuntimeException('Ungueltiges Manifest in der lokalen Datenbank.');
                    }
                    $name = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $manifest['manifest_id']) . '.json';
                    $stream = fopen($root . '/storage/manifests/' . $name, 'xb');
                    if ($stream === false) {
                        throw new RuntimeException('Manifestdatei konnte nicht eindeutig erstellt werden: ' . $name);
                    }
                    try {
                        if (fwrite($stream, $payload) !== strlen($payload)) {
                            throw new RuntimeException('Manifestdatei konnte nicht vollstaendig geschrieben werden.');
                        }
                    } finally {
                        fclose($stream);
                    }
                }
                $rows->closeCursor();
            } finally {
                if (isset($rows)) {
                    $rows->closeCursor();
                }
                $this->source->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }
            $this->copyTree($this->storage . '/data', $root . '/storage/data', true, 0);
            $this->copyTree($this->storage . '/uploads', $root . '/uploads', false, 0);
            $this->source->commit();
            $summary = (new MigrationPreflight($root, 'sqlite'))->inspect();
            $entries = (new MigrationPackage($root))->seal();
            return $summary + ['entries' => $entries, 'path' => $root];
        } finally {
            if ($sqlite !== null && $sqlite->inTransaction()) {
                $sqlite->rollBack();
            }
            if ($this->source->inTransaction()) {
                $this->source->rollBack();
            }
            umask($oldMask);
            fclose($lock);
        }
    }

    private function copyTree(string $source, string $target, bool $dataRoot, int $depth): void
    {
        if ($depth > 32 || is_link($source) || !is_dir($source)) {
            throw new RuntimeException('Exportverzeichnis fehlt oder ist unsicher: ' . $source);
        }
        foreach (new DirectoryIterator($source) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            $name = $entry->getFilename();
            if ($dataRoot && ($name === 'users.json' || $name === 'database.json' || $name === 'auth-epoch'
                || str_starts_with($name, 'database.json.') || str_starts_with($name, 'auth-epoch.')
                || str_starts_with($name, 'migration') || str_starts_with($name, 'retention'))) {
                continue;
            }
            if ($entry->isLink() || preg_match('/[\x00-\x1f]/', $name)) {
                throw new RuntimeException('Unsicherer Eintrag im Export: ' . $name);
            }
            $from = $entry->getPathname();
            $to = $target . '/' . $name;
            if ($entry->isDir()) {
                if (!mkdir($to, 0700)) {
                    throw new RuntimeException('Exportverzeichnis konnte nicht erstellt werden: ' . $name);
                }
                $this->copyTree($from, $to, false, $depth + 1);
            } elseif ($entry->isFile()) {
                clearstatcache(true, $from);
                $before = stat($from);
                if ($before === false || !copy($from, $to)) {
                    throw new RuntimeException('Datei konnte nicht exportiert werden: ' . $name);
                }
                clearstatcache(true, $from);
                $after = stat($from);
                $sourceHash = hash_file('sha256', $from);
                $targetHash = hash_file('sha256', $to);
                if ($after === false || $before['size'] !== $after['size'] || $before['mtime'] !== $after['mtime']
                    || $sourceHash === false || $targetHash === false || !hash_equals($sourceHash, $targetHash)) {
                    throw new RuntimeException('Datei hat sich beim Export geaendert: ' . $name);
                }
            } else {
                throw new RuntimeException('Nicht unterstuetzter Eintrag im Export: ' . $name);
            }
        }
    }
}
