<?php
declare(strict_types=1);

namespace FotoApp;

use RuntimeException;
use Throwable;

final class Installer
{
    public function __construct(private string $storage, private string $schema)
    {
    }

    public function install(array $config, string $admin, string $password): void
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,191}$/D', $admin) || strlen($password) < 12) {
            throw new RuntimeException('Administratorname oder Passwort ist ungueltig.');
        }
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string)($config['database'] ?? ''))) {
            throw new RuntimeException('Datenbankname ist ungueltig.');
        }
        if (is_link($this->storage) || (!is_dir($this->storage) && !mkdir($this->storage, 0700, true))) {
            throw new RuntimeException('Speicherverzeichnis ist nicht verfuegbar.');
        }
        $data = $this->storage . '/data';
        if (is_link($data) || (!is_dir($data) && !mkdir($data, 0700, true))) {
            throw new RuntimeException('Datenverzeichnis ist nicht verfuegbar.');
        }
        $path = $data . '/database.json';
        $lockPath = $this->storage . '/setup.lock';
        if (is_link($path) || is_link($lockPath)) {
            throw new RuntimeException('Unsicherer Installationspfad.');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Eine Einrichtung laeuft bereits.');
        }
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $pdo = null;
        $serverLock = false;
        try {
            if (file_exists($path)) {
                throw new RuntimeException('Die App ist bereits eingerichtet.');
            }
            $pdo = MySqlConnection::connectWithConfig($config);
            $lockName = 'fotoapp-install-' . substr(hash('sha256', $config['database']), 0, 40);
            $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $statement->execute([$lockName]);
            if ((int)$statement->fetchColumn() !== 1) {
                throw new RuntimeException('Eine Datenbankeinrichtung laeuft bereits.');
            }
            $serverLock = true;
            if ($pdo->query('SHOW FULL TABLES')->fetch() !== false) {
                throw new RuntimeException('Die Datenbank ist nicht leer. Einrichtung abgebrochen.');
            }
            $sql = file_get_contents($this->schema);
            if ($sql === false) {
                throw new RuntimeException('Datenbankschema ist nicht lesbar.');
            }
            foreach (explode(';', str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TABLE', $sql)) as $statementSql) {
                if (trim($statementSql) !== '') {
                    $pdo->exec($statementSql);
                }
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($hash === false) {
                throw new RuntimeException('Administratorpasswort konnte nicht gespeichert werden.');
            }
            $now = date('c');
            $statement = $pdo->prepare('INSERT INTO users (username, password_hash, role, active, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)');
            $statement->execute([$admin, $hash, 'admin', $now, $now]);
            $json = json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $oldMask = umask(0077);
            try {
                $written = file_put_contents($temporary, $json, LOCK_EX);
            } finally {
                umask($oldMask);
            }
            if ($written === false || !chmod($temporary, 0600) || !rename($temporary, $path)) {
                throw new RuntimeException('Datenbankkonfiguration konnte nicht sicher gespeichert werden.');
            }
        } finally {
            if (is_file($temporary) && !unlink($temporary)) {
                error_log('Installationsdatei konnte nicht entfernt werden.');
            }
            if ($serverLock && $pdo !== null) {
                try {
                    $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $statement->execute([$lockName]);
                } catch (Throwable $error) {
                    error_log('MySQL-Installationssperre konnte nicht freigegeben werden: ' . $error->getMessage());
                }
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
