<?php
declare(strict_types=1);

namespace FotoApp;

use phpseclib3\Net\SFTP;
use RuntimeException;

final class MigrationSource
{
    private SFTP|\FTP\Connection $connection;
    private string $protocol;

    public function __construct(array $config)
    {
        $this->protocol = (string)$config['protocol'];
        if ($this->protocol === 'sftp') {
            $sftp = new SFTP($config['host'], (int)$config['port'], 30);
            $key = $sftp->getServerPublicHostKey();
            $parts = is_string($key) ? explode(' ', $key) : [];
            $binary = isset($parts[1]) ? base64_decode($parts[1], true) : false;
            $actual = $binary === false ? '' : 'SHA256:' . rtrim(base64_encode(hash('sha256', $binary, true)), '=');
            if ($actual === '') {
                throw new RuntimeException('SFTP-Hostschluessel konnte nicht abgerufen werden. Host, Port und Netzwerkverbindung pruefen.');
            }
            if (!hash_equals((string)$config['fingerprint'], $actual)) {
                throw new RuntimeException('SFTP-Hostschluessel stimmt nicht mit dem konfigurierten Fingerprint ueberein.');
            }
            if (!$sftp->login($config['username'], $config['password'])) {
                throw new RuntimeException('SFTP-Anmeldung fehlgeschlagen.');
            }
            $sftp->disableStatCache();
            $this->connection = $sftp;
            return;
        }
        if ($this->protocol !== 'ftp') {
            throw new RuntimeException('Nicht unterstuetztes Migrationsprotokoll.');
        }
        $ftp = @ftp_connect($config['host'], (int)$config['port'], 30);
        if ($ftp === false) {
            throw new RuntimeException('FTP-Verbindung fehlgeschlagen. Host, Port und Netzwerkverbindung pruefen.');
        }
        if (!@ftp_login($ftp, $config['username'], $config['password']) || !@ftp_pasv($ftp, true)) {
            ftp_close($ftp);
            throw new RuntimeException('FTP-Anmeldung oder Passivmodus fehlgeschlagen.');
        }
        $this->connection = $ftp;
    }

    public function entries(string $path): array
    {
        if ($this->connection instanceof SFTP) {
            $entries = $this->connection->rawlist($path);
            if ($entries === false) {
                throw new RuntimeException('SFTP-Verzeichnis konnte nicht gelesen werden: ' . $path);
            }
            $result = [];
            foreach ($entries as $name => $attributes) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $type = $attributes['type'] ?? null;
                $result[$name] = ['type' => $type === 2 ? 'dir' : ($type === 1 ? 'file' : 'other')];
            }
            return $result;
        }
        $entries = @ftp_mlsd($this->connection, $path);
        if ($entries === false) {
            throw new RuntimeException('FTP-Verzeichnis konnte nicht per MLSD gelesen werden: ' . $path);
        }
        $result = [];
        foreach ($entries as $entry) {
            $name = (string)($entry['name'] ?? '');
            $type = strtolower((string)($entry['type'] ?? ''));
            if ($name === '.' || $name === '..' || $type === 'cdir' || $type === 'pdir') {
                continue;
            }
            $result[$name] = ['type' => $type === 'file' || $type === 'dir' ? $type : 'other'];
        }
        return $result;
    }

    public function stat(string $path): array
    {
        if ($this->connection instanceof SFTP) {
            $attributes = $this->connection->lstat($path);
            if ($attributes === false || ($attributes['type'] ?? null) !== 1 || !isset($attributes['size'], $attributes['mtime'])) {
                throw new RuntimeException('SFTP-Datei konnte nicht geprueft werden: ' . $path);
            }
            return ['size' => (int)$attributes['size'], 'mtime' => (int)$attributes['mtime']];
        }
        $size = @ftp_size($this->connection, $path);
        $mtime = @ftp_mdtm($this->connection, $path);
        if ($size < 0 || $mtime < 0) {
            throw new RuntimeException('FTP-Dateigroesse oder Aenderungszeit nicht verfuegbar: ' . $path);
        }
        return ['size' => $size, 'mtime' => $mtime];
    }

    public function download(string $path, $stream): void
    {
        $success = $this->connection instanceof SFTP
            ? $this->connection->get($path, $stream)
            : @ftp_fget($this->connection, $stream, $path, FTP_BINARY);
        if ($success !== true) {
            throw new RuntimeException('Quelldatei konnte nicht uebertragen werden: ' . $path);
        }
    }
}
