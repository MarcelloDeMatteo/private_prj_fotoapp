<?php
declare(strict_types=1);

namespace FotoApp;

use DirectoryIterator;
use PDO;
use RuntimeException;

final class MigrationPreflight
{
    public function __construct(private string $stage, private string $userSource = 'auto')
    {
    }

    public function inspect(): array
    {
        $users = [];
        $admins = 0;
        foreach ($this->users() as $user) {
            $id = (int)$user['id'];
            $users[$id] = true;
            if ($user['role'] === 'admin' && (int)$user['active'] === 1) {
                $admins++;
            }
        }
        if ($admins === 0) {
            throw new RuntimeException('Die Quell-Datenbank enthaelt keinen aktiven Administrator.');
        }
        foreach (['settings.json', 'categories.json'] as $name) {
            $path = $this->stage . '/storage/data/' . $name;
            if (is_link($path)) {
                throw new RuntimeException('Symbolischer Link in den Quelleinstellungen: ' . $name);
            }
            if (is_file($path)) {
                $value = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($value)) {
                    throw new RuntimeException('Ungueltige Quelleinstellungen: ' . $name);
                }
            }
        }
        $manifests = 0;
        $photos = 0;
        foreach ($this->manifests() as $manifest) {
            $owner = (int)($manifest['user_id'] ?? 0);
            if (!isset($users[$owner])) {
                throw new RuntimeException('Auftrag verweist auf einen unbekannten Benutzer: ' . $manifest['manifest_id']);
            }
            foreach ($manifest['photos'] as $photo) {
                if (!is_array($photo)) {
                    throw new RuntimeException('Ungueltiger Fotoeintrag: ' . $manifest['manifest_id']);
                }
                $name = $photo['file_name'] ?? null;
                if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
                    || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
                    throw new RuntimeException('Ungueltiger Fotodateiname: ' . $manifest['manifest_id']);
                }
                $path = $this->stage . '/uploads/' . $name;
                if (is_link($path) || !is_file($path)) {
                    throw new RuntimeException('Fotodatei fehlt in der Zwischenkopie: ' . $name);
                }
                $oldPath = $photo['local_path'] ?? null;
                if (!is_string($oldPath) || basename(str_replace('\\', '/', $oldPath)) !== $name) {
                    throw new RuntimeException('Fotopfad stimmt nicht mit dem Dateinamen ueberein: ' . $name);
                }
                $photos++;
            }
            $manifests++;
        }
        return ['users' => count($users), 'manifests' => $manifests, 'photos' => $photos];
    }

    public function users(): array
    {
        if (!in_array($this->userSource, ['auto', 'sqlite', 'json'], true)) {
            throw new RuntimeException('Unbekannte Benutzerquelle.');
        }
        $databaseConfig = $this->stage . '/storage/data/database.json';
        if (file_exists($databaseConfig) || is_link($databaseConfig)) {
            throw new RuntimeException('Die Quelle enthaelt eine MySQL-Konfiguration; diese Migration unterstuetzt nur SQLite oder dateibasierte Benutzer.');
        }
        $database = $this->openDatabase();
        $sqliteUsers = $this->normalizeUsers($database->query('SELECT id, username, password_hash, role, active, created_at, updated_at FROM users')->fetchAll());
        $path = $this->stage . '/storage/data/users.json';
        if (is_link($path)) {
            throw new RuntimeException('Symbolischer Link in der Benutzerquelle.');
        }
        $jsonUsers = null;
        if (is_file($path)) {
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('Dateibasierte Benutzer koennen nicht gelesen werden.');
            }
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new RuntimeException('Dateibasierte Benutzer sind ungueltig.');
            }
            $jsonUsers = $this->normalizeUsers($decoded);
        }
        if ($this->userSource === 'json') {
            if ($jsonUsers === null) {
                throw new RuntimeException('Dateibasierte Benutzerquelle fehlt.');
            }
            return array_values($jsonUsers);
        }
        if ($this->userSource === 'auto' && $jsonUsers !== null && $jsonUsers !== $sqliteUsers) {
            throw new RuntimeException('SQLite und users.json enthalten unterschiedliche Benutzer. Bitte die aktive Benutzerquelle auf dem alten Server klaeren und auswaehlen.');
        }
        return array_values($sqliteUsers);
    }

    private function normalizeUsers(array $rows): array
    {
        $users = [];
        $names = [];
        foreach ($rows as $user) {
            if (!is_array($user) || !isset($user['id'], $user['username'], $user['password_hash'], $user['role'],
                $user['active'], $user['created_at'], $user['updated_at'])
                || !ctype_digit((string)$user['id']) || (int)$user['id'] < 1
                || !is_string($user['username']) || $user['username'] === ''
                || !is_string($user['password_hash']) || $user['password_hash'] === ''
                || !in_array($user['role'], ['admin', 'user'], true)
                || !in_array((string)$user['active'], ['0', '1'], true)
                || !is_string($user['created_at']) || !is_string($user['updated_at'])) {
                throw new RuntimeException('Ungueltiger Benutzer in der Quelle.');
            }
            $id = (int)$user['id'];
            if (isset($users[$id]) || isset($names[$user['username']])) {
                throw new RuntimeException('Doppelter Benutzer in der Quelle.');
            }
            $names[$user['username']] = true;
            $users[$id] = [
                'id' => $id,
                'username' => $user['username'],
                'password_hash' => $user['password_hash'],
                'role' => $user['role'],
                'active' => (int)$user['active'],
                'created_at' => $user['created_at'],
                'updated_at' => $user['updated_at'],
            ];
        }
        ksort($users, SORT_NUMERIC);
        return $users;
    }

    public function openDatabase(): PDO
    {
        $path = $this->stage . '/storage/app.sqlite';
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('SQLite-Datei fehlt in der Zwischenkopie.');
        }
        $database = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $database->exec('PRAGMA query_only = ON');
        if ($database->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException('SQLite-Integritaetspruefung fehlgeschlagen.');
        }
        return $database;
    }

    public function manifests(): \Generator
    {
        $directory = $this->stage . '/storage/manifests';
        if (is_link($directory) || !is_dir($directory)) {
            throw new RuntimeException('Manifestverzeichnis fehlt in der Zwischenkopie.');
        }
        foreach (new DirectoryIterator($directory) as $file) {
            if ($file->isDot()) {
                continue;
            }
            if ($file->isLink() || !$file->isFile() || strtolower($file->getExtension()) !== 'json') {
                throw new RuntimeException('Unerwarteter Eintrag im Manifestverzeichnis: ' . $file->getFilename());
            }
            $content = file_get_contents($file->getPathname());
            if ($content === false) {
                throw new RuntimeException('Manifest nicht lesbar: ' . $file->getFilename());
            }
            $manifest = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || !is_string($manifest['manifest_id'] ?? null)
                || $manifest['manifest_id'] === '' || !is_array($manifest['photos'] ?? null)
                || preg_replace('/[^a-zA-Z0-9_\-]/', '_', $manifest['manifest_id']) . '.json' !== $file->getFilename()) {
                throw new RuntimeException('Ungueltiges Manifest: ' . $file->getFilename());
            }
            yield $manifest;
        }
    }
}
