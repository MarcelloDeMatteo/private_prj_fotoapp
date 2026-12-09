<?php
declare(strict_types=1);

namespace FotoApp;

use RuntimeException;

final class MigrationConfig
{
    public static function load(): array
    {
        $path = APP_DATA . '/migration-config.json';
        if (!is_file($path)) {
            return ['enabled' => false, 'protocol' => 'sftp', 'host' => '', 'port' => 22, 'username' => '', 'password' => '', 'fingerprint' => '', 'storage_path' => '', 'uploads_path' => ''];
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException('Migrationseinstellungen konnten nicht gelesen werden.');
        }
        $config = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($config)) {
            throw new RuntimeException('Migrationseinstellungen sind ungueltig.');
        }
        return $config;
    }

    public static function save(array $input): void
    {
        $previous = self::load();
        $connection = self::connection($input);
        $storage = self::path((string)($input['storage_path'] ?? ''));
        $uploads = self::path((string)($input['uploads_path'] ?? ''));
        $schedule = MigrationSchedule::settings($input);
        $final = !empty($input['final_cutover']);
        $userSource = (string)($input['user_source'] ?? 'auto');
        if (!in_array($userSource, ['auto', 'sqlite', 'json'], true)) {
            throw new RuntimeException('Ungueltige Benutzerquelle.');
        }
        if ($final && (empty($input['enabled']) || $schedule['schedule_type'] !== 'once'
            || empty($input['source_stopped']) || empty($input['source_backend_confirm']))) {
            throw new RuntimeException('Die finale Uebernahme erfordert eine einmalige Planung, eine gestoppte Quelle und die Bestaetigung des SQLite-/Dateibetriebs.');
        }
        if (!empty($input['enabled']) && $schedule['schedule_type'] === 'once'
            && (empty($previous['enabled']) || MigrationSchedule::settings($previous) !== $schedule
                || ($final && empty($previous['final_cutover'])))
            && MigrationSchedule::dateTime($schedule['schedule_date'], $schedule['schedule_time']) <= new \DateTimeImmutable('now')) {
            throw new RuntimeException('Der einmalige Kopierlauf muss in der Zukunft liegen.');
        }
        $config = ['enabled' => !empty($input['enabled'])] + $connection + [
            'storage_path' => $storage,
            'uploads_path' => $uploads,
            'final_cutover' => $final,
            'user_source' => $userSource,
        ] + $schedule;
        self::write($config);
    }

    public static function saveConnection(array $input): void
    {
        $previous = self::load();
        if (!empty($previous['enabled'])) {
            throw new RuntimeException('Bitte zuerst die Zeitplanung deaktivieren, bevor die Verbindung separat geaendert wird.');
        }
        $connection = self::connection($input, true);
        $changed = false;
        foreach (['protocol', 'host', 'port', 'username'] as $name) {
            if ((string)($previous[$name] ?? '') !== (string)$connection[$name]) {
                $changed = true;
            }
        }
        $config = array_replace($previous, $connection);
        if ($changed) {
            $config['storage_path'] = '';
            $config['uploads_path'] = '';
        }
        self::write($config);
    }

    private static function write(array $config): void
    {
        $path = APP_DATA . '/migration-config.json';
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $oldMask = umask(0077);
            try {
                $written = file_put_contents($temporary, $json, LOCK_EX);
            } finally {
                umask($oldMask);
            }
            if ($written === false || !chmod($temporary, 0600) || !rename($temporary, $path)) {
                throw new RuntimeException('Migrationseinstellungen konnten nicht sicher gespeichert werden.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function connection(array $input, bool $allowMissingFingerprint = false): array
    {
        $previous = self::load();
        $protocol = (string)($input['protocol'] ?? '');
        $host = trim((string)($input['host'] ?? ''));
        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT);
        $username = trim((string)($input['username'] ?? ''));
        $password = (string)($input['password'] ?? '');
        $fingerprint = trim((string)($input['fingerprint'] ?? ''));
        if ($password === '' && (string)($previous['password'] ?? '') !== '') {
            foreach (['protocol' => $protocol, 'host' => $host, 'port' => $port, 'username' => $username] as $name => $value) {
                if ((string)($previous[$name] ?? '') !== (string)$value) {
                    throw new RuntimeException('Bei geaenderter Verbindung bitte das Passwort erneut eingeben.');
                }
            }
            $password = (string)$previous['password'];
        }
        if (!in_array($protocol, ['sftp', 'ftp'], true) || !preg_match('/^[A-Za-z0-9.-]+$/D', $host)
            || $port === false || $port === null || $port < 1 || $port > 65535 || $username === '' || $password === '') {
            throw new RuntimeException('Protokoll, Host, Port, Benutzer und Passwort sind erforderlich.');
        }
        if ($protocol === 'sftp' && !($allowMissingFingerprint && $fingerprint === '')) {
            $encoded = str_starts_with($fingerprint, 'SHA256:') ? substr($fingerprint, 7) : $fingerprint;
            $decoded = base64_decode($encoded, true);
            if ($decoded === false || strlen($decoded) !== 32) {
                throw new RuntimeException('Der SFTP-Hostschluessel-Fingerprint muss ein SHA256-Fingerprint sein.');
            }
            $fingerprint = 'SHA256:' . rtrim(base64_encode($decoded), '=');
        }
        return [
            'protocol' => $protocol,
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'password' => $password,
            'fingerprint' => $fingerprint,
        ];
    }

    public static function path(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path[0] !== '/' || str_contains($path, '\\') || preg_match('/[\x00-\x1f]|(^|\/)\.\.?($|\/)/', $path)) {
            throw new RuntimeException('Quellpfade muessen absolute Pfade ohne Punktsegmente sein.');
        }
        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
