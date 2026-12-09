<?php
declare(strict_types=1);

namespace FotoApp;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationTest
{
    public function __construct(
        private $entries,
        private $stat,
        private $download,
        private $progress,
        private string $storage,
        private PDO $target
    ) {
    }

    public function run(array $config): array
    {
        $base = $this->storage . '/migration';
        if (is_link($base) || !is_dir($base)) {
            throw new RuntimeException('Migrationsverzeichnis ist nicht sicher.');
        }
        $stage = $base . '/test-' . bin2hex(random_bytes(8));
        if (!mkdir($stage, 0700) || !mkdir($stage . '/storage', 0700)
            || !mkdir($stage . '/storage/data', 0700) || !mkdir($stage . '/storage/manifests', 0700)
            || !mkdir($stage . '/uploads', 0700)) {
            throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
        }
        $storage = rtrim((string)$config['storage_path'], '/');
        $uploads = rtrim((string)$config['uploads_path'], '/');
        $root = ($this->entries)($storage === '' ? '/' : $storage);
        foreach (['app.sqlite' => 'file', 'data' => 'dir', 'manifests' => 'dir'] as $name => $type) {
            if (($root[$name]['type'] ?? '') !== $type) {
                throw new RuntimeException('Quellverzeichnis muss app.sqlite sowie data und manifests enthalten.');
            }
        }
        $entries = ($this->entries)($storage . '/manifests');
        unset($entries['.broadcast_message.json']);
        ksort($entries, SORT_STRING);
        $groups = [];
        $selected = [];
        $scanned = 0;
        $scanTotal = count($entries);
        ($this->progress)(['phase' => 'selecting', 'scanned' => 0, 'scan_total' => $scanTotal]);
        foreach ($entries as $name => $entry) {
            $name = (string)$name;
            if (!$this->safeName($name) || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'json'
                || ($entry['type'] ?? '') !== 'file') {
                throw new RuntimeException('Unerwarteter Eintrag im Quell-Manifestverzeichnis.');
            }
            $content = $this->readRemote($storage . '/manifests/' . $name);
            $manifest = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($manifest)) {
                throw new RuntimeException('Ungueltiger Auftrag im Quell-Manifestverzeichnis: ' . $name);
            }
            $id = $manifest['manifest_id'] ?? null;
            $order = $manifest['order_number'] ?? null;
            $owner = $manifest['user_id'] ?? null;
            if (!is_string($id) || $id === ''
                || preg_replace('/[^a-zA-Z0-9_\-]/', '_', $id) . '.json' !== $name
                || !is_string($order) || $order === '' || !ctype_digit((string)$owner) || (int)$owner < 1
                || !is_array($manifest['photos'] ?? null)) {
                throw new RuntimeException('Ungueltiger Auftrag im Quell-Manifestverzeichnis: ' . $name);
            }
            $key = json_encode([strtolower($order), (int)$owner], JSON_THROW_ON_ERROR);
            if (isset($groups[$key]) || count($groups) < 10) {
                $groups[$key] = true;
                $selected[] = $manifest;
                if (file_put_contents($stage . '/storage/manifests/' . $name, $content, LOCK_EX) === false) {
                    throw new RuntimeException('Testauftrag konnte nicht gespeichert werden.');
                }
            }
            $scanned++;
            ($this->progress)(['phase' => 'selecting', 'scanned' => $scanned, 'scan_total' => $scanTotal]);
        }
        if (count($groups) !== 10) {
            throw new RuntimeException('Weniger als zehn Auftragsgruppen in der Quelle gefunden: ' . count($groups));
        }
        $after = ($this->entries)($storage . '/manifests');
        unset($after['.broadcast_message.json']);
        ksort($after, SORT_STRING);
        if ($entries !== $after) {
            throw new RuntimeException('Auftragsverzeichnis hat sich waehrend der Auswahl geaendert. Test erneut starten.');
        }
        $data = ($this->entries)($storage . '/data');
        $files = [];
        foreach (['app.sqlite', 'app.sqlite-wal', 'app.sqlite-shm'] as $name) {
            if (isset($root[$name])) {
                if (($root[$name]['type'] ?? '') !== 'file') {
                    throw new RuntimeException('SQLite-Datei ist keine regulaere Datei: ' . $name);
                }
                $files[$storage . '/' . $name] = $stage . '/storage/' . $name;
            }
        }
        foreach (['users.json', 'database.json'] as $name) {
            if (isset($data[$name])) {
                if (($data[$name]['type'] ?? '') !== 'file') {
                    throw new RuntimeException('Benutzerquelle ist keine regulaere Datei: ' . $name);
                }
                $files[$storage . '/data/' . $name] = $stage . '/storage/data/' . $name;
            }
        }
        $photoNames = [];
        foreach ($selected as $manifest) {
            foreach ($manifest['photos'] as $photo) {
                $name = is_array($photo) ? ($photo['file_name'] ?? null) : null;
                if (!is_string($name) || !$this->safeName($name) || isset($photoNames[$name])) {
                    throw new RuntimeException('Ungueltiger oder mehrfach referenzierter Fotodateiname im Test.');
                }
                $photoNames[$name] = true;
                $files[$uploads . '/' . $name] = $stage . '/uploads/' . $name;
            }
        }
        $result = ['copied' => 0, 'unchanged' => 0, 'bytes' => 0, 'total' => count($files)];
        ($this->progress)(['phase' => 'copying', 'result' => $result]);
        foreach ($files as $remote => $local) {
            $result['bytes'] += $this->copyRemote($remote, $local);
            $result['copied']++;
            ($this->progress)(['phase' => 'copying', 'result' => $result]);
        }
        ($this->progress)(['phase' => 'verifying', 'result' => $result]);
        $preflight = new MigrationPreflight($stage, (string)($config['user_source'] ?? 'auto'));
        $summary = $preflight->inspect();
        if ($summary['manifests'] !== count($selected) || $summary['photos'] !== count($photoNames)) {
            throw new RuntimeException('Testdaten stimmen nicht mit der Auswahl ueberein.');
        }
        ($this->progress)(['phase' => 'importing', 'result' => $result]);
        $this->import($selected, $stage);
        return $result + ['test_orders' => count($groups), 'test_manifests' => count($selected), 'test_photos' => count($photoNames)];
    }

    private function import(array $manifests, string $stage): void
    {
        $lock = MaintenanceGate::acquire($this->storage, true, 60);
        $created = [];
        $commitStarted = false;
        try {
            $uploads = $this->storage . '/uploads';
            if (is_link($uploads) || !is_dir($uploads)) {
                throw new RuntimeException('Ziel-Uploadverzeichnis ist nicht sicher.');
            }
            $this->target->beginTransaction();
            $user = $this->target->prepare('SELECT username FROM users WHERE id = ?');
            $group = $this->target->prepare('SELECT COUNT(*) FROM manifests WHERE BINARY LOWER(order_number) = BINARY LOWER(?) AND user_id = ?');
            $id = $this->target->prepare('SELECT COUNT(*) FROM manifests WHERE manifest_id = ?');
            $checked = [];
            $store = new MySqlManifestStore($this->target);
            foreach ($manifests as $manifest) {
                $owner = (int)$manifest['user_id'];
                $user->execute([$owner]);
                if ($user->fetchColumn() !== ($manifest['username'] ?? null)) {
                    throw new RuntimeException('Der Auftragsbenutzer fehlt im Ziel oder hat eine andere ID. Bestehende Benutzer werden nicht geaendert.');
                }
                $key = json_encode([strtolower((string)$manifest['order_number']), $owner], JSON_THROW_ON_ERROR);
                if (!isset($checked[$key])) {
                    $group->execute([$manifest['order_number'], $owner]);
                    if ((int)$group->fetchColumn() !== 0) {
                        throw new RuntimeException('Eine Test-Auftragsgruppe existiert bereits im Ziel; bitte Konflikt zuerst pruefen.');
                    }
                    $checked[$key] = true;
                }
                $id->execute([$manifest['manifest_id']]);
                if ((int)$id->fetchColumn() !== 0) {
                    throw new RuntimeException('Ein Testauftrag existiert bereits im Ziel.');
                }
                foreach ($manifest['photos'] as &$photo) {
                    $name = $photo['file_name'];
                    $from = $stage . '/uploads/' . $name;
                    $to = $uploads . '/' . $name;
                    if (is_link($to) || file_exists($to)) {
                        throw new RuntimeException('Ein Testfoto existiert bereits im Ziel: ' . $name);
                    }
                    $input = fopen($from, 'rb');
                    if ($input === false) {
                        throw new RuntimeException('Testfoto kann nicht gelesen werden.');
                    }
                    $output = fopen($to, 'xb');
                    if ($output === false) {
                        fclose($input);
                        throw new RuntimeException('Testfoto konnte nicht exklusiv angelegt werden.');
                    }
                    $created[] = $to;
                    try {
                        if (stream_copy_to_stream($input, $output) === false || !fflush($output)) {
                            throw new RuntimeException('Testfoto konnte nicht vollstaendig kopiert werden.');
                        }
                    } finally {
                        fclose($input);
                        fclose($output);
                    }
                    $before = hash_file('sha256', $from);
                    $after = hash_file('sha256', $to);
                    if (!is_string($before) || !is_string($after) || !hash_equals($before, $after)) {
                        throw new RuntimeException('Testfoto stimmt nach der Uebernahme nicht ueberein.');
                    }
                    $photo['local_path'] = $to;
                }
                unset($photo);
                $store->insert($manifest);
            }
            $commitStarted = true;
            $this->target->commit();
        } catch (Throwable $error) {
            if (!$commitStarted) {
                if ($this->target->inTransaction()) {
                    try {
                        $this->target->rollBack();
                    } catch (Throwable $rollbackError) {
                        error_log('Rollback des Testimports fehlgeschlagen: ' . $rollbackError->getMessage());
                        throw new RuntimeException('Rollback des Testimports fehlgeschlagen; Ziel und Testbilder manuell pruefen.', 0, $error);
                    }
                }
                $cleanupFailed = false;
                foreach ($created as $path) {
                    if (!unlink($path)) {
                        error_log('Testfoto konnte nicht zurueckgenommen werden: ' . $path);
                        $cleanupFailed = true;
                    }
                }
                if ($cleanupFailed) {
                    throw new RuntimeException('Testimport zurueckgerollt, aber einzelne Testbilder konnten nicht entfernt werden; Ziel pruefen.', 0, $error);
                }
            } else {
                throw new RuntimeException('Ergebnis des Testimports unklar; vor erneutem Start Ziel pruefen.', 0, $error);
            }
            throw $error;
        } finally {
            fclose($lock);
        }
    }

    private function readRemote(string $remote): string
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('Temporaere Datei konnte nicht erstellt werden.');
        }
        try {
            $this->downloadChecked($remote, $stream);
            if (!rewind($stream)) {
                throw new RuntimeException('Temporaere Datei konnte nicht gelesen werden.');
            }
            $content = stream_get_contents($stream);
            if ($content === false) {
                throw new RuntimeException('Quelldatei konnte nicht gelesen werden.');
            }
            return $content;
        } finally {
            fclose($stream);
        }
    }

    private function copyRemote(string $remote, string $local): int
    {
        $stream = fopen($local, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Testdatei konnte nicht erstellt werden.');
        }
        try {
            return $this->downloadChecked($remote, $stream);
        } finally {
            fclose($stream);
        }
    }

    private function downloadChecked(string $remote, $stream): int
    {
        $before = ($this->stat)($remote);
        ($this->download)($remote, $stream);
        $size = ftell($stream);
        $after = ($this->stat)($remote);
        if ($size === false || $size !== $before['size'] || $before !== $after || !fflush($stream)) {
            throw new RuntimeException('Quelldatei hat sich waehrend der Uebertragung geaendert: ' . $remote);
        }
        return $size;
    }

    private function safeName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && !str_contains($name, '/')
            && !str_contains($name, '\\') && !preg_match('/[\x00-\x1f]/', $name);
    }
}
