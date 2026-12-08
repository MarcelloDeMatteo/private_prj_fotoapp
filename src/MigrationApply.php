<?php
declare(strict_types=1);

namespace FotoApp;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationApply
{
    public function __construct(private string $storage, private PDO $target)
    {
    }

    public function run(string $stage, MigrationPreflight $preflight): array
    {
        $summary = $preflight->inspect();
        $lock = MaintenanceGate::acquire($this->storage, true, 60);
        $marker = $this->storage . '/cutover.json';
        $recoveryRoot = $this->storage . '/recovery';
        $recovery = $recoveryRoot . '/cutover-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6));
        $changes = [];
        $commitStarted = false;
        $marked = false;
        try {
            if (is_link($recoveryRoot) || (!is_dir($recoveryRoot) && !mkdir($recoveryRoot, 0700, true))
                || !mkdir($recovery, 0700) || !mkdir($recovery . '/data', 0700)) {
                throw new RuntimeException('Sicherungsverzeichnis konnte nicht erstellt werden.');
            }
            $this->writeMarker($marker, ['state' => 'preparing', 'recovery' => $recovery, 'stage' => $stage]);
            $marked = true;
            $this->backupTable('users', $recovery . '/users.jsonl');
            $this->backupTable('manifests', $recovery . '/manifests.jsonl');
            $this->writeMarker($marker, ['state' => 'importing', 'recovery' => $recovery, 'stage' => $stage]);

            $sourceUsers = $preflight->users();
            $this->target->beginTransaction();
            $this->target->exec('DELETE FROM manifests');
            $this->target->exec('DELETE FROM users');
            $insert = $this->target->prepare('INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (:id, :username, :password_hash, :role, :active, :created_at, :updated_at)');
            $userCount = 0;
            foreach ($sourceUsers as $user) {
                $insert->execute($user);
                $userCount++;
            }
            $store = new MySqlManifestStore($this->target);
            $manifestCount = 0;
            foreach ($preflight->manifests() as $manifest) {
                foreach ($manifest['photos'] as &$photo) {
                    $photo['local_path'] = $this->storage . '/uploads/' . $photo['file_name'];
                }
                unset($photo);
                $store->save($manifest);
                $manifestCount++;
            }
            if ($userCount !== $summary['users'] || $manifestCount !== $summary['manifests']
                || (int)$this->target->query('SELECT COUNT(*) FROM users')->fetchColumn() !== $userCount
                || (int)$this->target->query('SELECT COUNT(*) FROM manifests')->fetchColumn() !== $manifestCount) {
                throw new RuntimeException('Importierte Daten stimmen nicht mit der Vorpruefung ueberein.');
            }
            $this->writeMarker($marker, ['state' => 'switching_files', 'recovery' => $recovery, 'stage' => $stage]);
            $this->swap($stage . '/uploads', $this->storage . '/uploads', $recovery . '/uploads', $changes);
            $this->swap($stage . '/storage/manifests', $this->storage . '/manifests', $recovery . '/manifests', $changes);
            $sourceData = $stage . '/storage/data';
            $targetData = $this->storage . '/data';
            $names = array_unique(array_merge($this->dataNames($sourceData), $this->dataNames($targetData)));
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                $this->swap($sourceData . '/' . $name, $targetData . '/' . $name, $recovery . '/data/' . $name, $changes);
            }
            $this->disableRetention($targetData, $recovery);
            $this->invalidateSessions($targetData);
            $this->writeMarker($marker, ['state' => 'committing', 'recovery' => $recovery, 'stage' => $stage]);
            $commitStarted = true;
            $this->target->commit();
            $this->writeMarker($marker, ['state' => 'committed', 'recovery' => $recovery, 'stage' => $stage]);
            if (!unlink($marker)) {
                throw new RuntimeException('Wartungsmarkierung konnte nicht entfernt werden.');
            }
            $marked = false;
            return $summary + ['backup' => $recovery];
        } catch (Throwable $error) {
            $reverted = !$commitStarted;
            if (!$commitStarted && $this->target->inTransaction()) {
                try {
                    $this->target->rollBack();
                } catch (Throwable $rollbackError) {
                    $reverted = false;
                    error_log('Datenbank-Rollback fehlgeschlagen: ' . $rollbackError->getMessage());
                }
            }
            if (!$commitStarted) {
                foreach (array_reverse($changes) as $change) {
                    if ($change['applied'] && !rename($change['target'], $change['source'])) {
                        $reverted = false;
                        error_log('Quelldatei konnte nicht zurueckverschoben werden: ' . $change['target']);
                    }
                    if ($change['backed_up'] && !rename($change['backup'], $change['target'])) {
                        $reverted = false;
                        error_log('Zieldatei konnte nicht wiederhergestellt werden: ' . $change['target']);
                    }
                }
            }
            if ($marked && $reverted && is_file($marker) && unlink($marker)) {
                $marked = false;
            }
            if ($marked) {
                throw new RuntimeException('Uebernahme unterbrochen; App bleibt gesperrt. Sicherung pruefen: ' . $recovery, 0, $error);
            }
            throw $error;
        } finally {
            fclose($lock);
        }
    }

    private function backupTable(string $table, string $path): void
    {
        $oldMask = umask(0077);
        try {
            $stream = fopen($path, 'xb');
        } finally {
            umask($oldMask);
        }
        if ($stream === false) {
            throw new RuntimeException('Datenbanksicherung konnte nicht erstellt werden: ' . $table);
        }
        try {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('Datenbanksicherung konnte nicht geschuetzt werden.');
            }
            $this->target->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $statement = $this->target->query('SELECT * FROM ' . $table);
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
                if (fwrite($stream, $line) !== strlen($line)) {
                    throw new RuntimeException('Datenbanksicherung konnte nicht vollstaendig geschrieben werden.');
                }
            }
            $statement->closeCursor();
            if (!fflush($stream) || (function_exists('fsync') && !fsync($stream))) {
                throw new RuntimeException('Datenbanksicherung konnte nicht synchronisiert werden.');
            }
        } finally {
            if (isset($statement)) {
                $statement->closeCursor();
            }
            $this->target->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            fclose($stream);
        }
    }

    private function dataNames(string $directory): array
    {
        if (is_link($directory) || !is_dir($directory)) {
            throw new RuntimeException('Datenverzeichnis fehlt oder ist unsicher.');
        }
        $names = scandir($directory);
        if ($names === false) {
            throw new RuntimeException('Datenverzeichnis konnte nicht gelesen werden.');
        }
        return array_values(array_filter($names, static function (string $name): bool {
            return $name !== '.' && $name !== '..' && $name !== 'database.json'
                && $name !== 'auth-epoch' && !str_starts_with($name, 'database.json.')
                && !str_starts_with($name, 'migration') && !str_starts_with($name, 'retention');
        }));
    }

    private function swap(string $source, string $target, string $backup, array &$changes): void
    {
        if (is_link($source) || is_link($target) || is_link($backup) || file_exists($backup)) {
            throw new RuntimeException('Unsicherer Dateipfad bei der Uebernahme: ' . $target);
        }
        $change = ['source' => $source, 'target' => $target, 'backup' => $backup, 'backed_up' => false, 'applied' => false];
        $changes[] = $change;
        $index = count($changes) - 1;
        if (file_exists($target)) {
            if (!rename($target, $backup)) {
                throw new RuntimeException('Zieldatei konnte nicht gesichert werden: ' . $target);
            }
            $changes[$index]['backed_up'] = true;
        }
        if (file_exists($source)) {
            if (!rename($source, $target)) {
                throw new RuntimeException('Quelldatei konnte nicht uebernommen werden: ' . $source);
            }
            $changes[$index]['applied'] = true;
        }
    }

    private function invalidateSessions(string $data): void
    {
        $path = $data . '/auth-epoch';
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            if (is_link($path) || file_put_contents($temporary, bin2hex(random_bytes(32)), LOCK_EX) === false
                || !rename($temporary, $path)) {
                throw new RuntimeException('Sitzungen konnten nicht ungueltig gemacht werden.');
            }
        } finally {
            if (is_file($temporary) && !unlink($temporary)) {
                error_log('Temporaere Sitzungsdatei konnte nicht entfernt werden.');
            }
        }
    }

    private function disableRetention(string $data, string $recovery): void
    {
        $path = $data . '/settings.json';
        if (!is_file($path)) {
            return;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException('Quelleinstellungen konnten nicht gelesen werden.');
        }
        $settings = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($settings)) {
            throw new RuntimeException('Quelleinstellungen sind ungueltig.');
        }
        if (!isset($settings['retention']) || !is_array($settings['retention'])) {
            $settings['retention'] = [];
        }
        $settings['retention']['enabled'] = false;
        $backup = $recovery . '/source-settings.json';
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $oldMask = umask(0077);
        try {
            if (file_put_contents($backup, $content, LOCK_EX) === false
                || !chmod($backup, 0600)
                || file_put_contents($temporary, json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), LOCK_EX) === false
                || !rename($temporary, $path)) {
                throw new RuntimeException('Aufbewahrung konnte nicht sicher deaktiviert werden.');
            }
        } finally {
            umask($oldMask);
            if (is_file($temporary) && !unlink($temporary)) {
                error_log('Temporaere Einstellungsdatei konnte nicht entfernt werden.');
            }
        }
    }

    private function writeMarker(string $path, array $state): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $oldMask = umask(0077);
            try {
                $written = file_put_contents($temporary, $json, LOCK_EX);
            } finally {
                umask($oldMask);
            }
            if ($written === false || !chmod($temporary, 0600) || !rename($temporary, $path)) {
                throw new RuntimeException('Wartungsmarkierung konnte nicht geschrieben werden.');
            }
        } finally {
            if (is_file($temporary) && !unlink($temporary)) {
                error_log('Temporaere Wartungsmarkierung konnte nicht entfernt werden.');
            }
        }
    }
}
