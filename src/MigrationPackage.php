<?php
declare(strict_types=1);

namespace FotoApp;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class MigrationPackage
{
    public function __construct(private string $root)
    {
    }

    public function seal(): int
    {
        $path = $this->root . '/package.json';
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Das Exportpaket ist bereits abgeschlossen.');
        }
        $files = $this->inventory();
        $json = json_encode(['version' => 1, 'files' => $files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $oldMask = umask(0077);
        try {
            $stream = fopen($path, 'xb');
        } finally {
            umask($oldMask);
        }
        if ($stream === false) {
            throw new RuntimeException('Paketpruefsummen konnten nicht erstellt werden.');
        }
        try {
            if (!chmod($path, 0600) || fwrite($stream, $json) !== strlen($json)
                || !fflush($stream) || (function_exists('fsync') && !fsync($stream))) {
                throw new RuntimeException('Paketpruefsummen konnten nicht sicher geschrieben werden.');
            }
        } finally {
            fclose($stream);
        }
        return count($files);
    }

    public function verify(): int
    {
        $path = $this->root . '/package.json';
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Abgeschlossenes Exportpaket fehlt.');
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException('Paketpruefsummen sind nicht lesbar.');
        }
        $package = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($package) || ($package['version'] ?? null) !== 1 || !is_array($package['files'] ?? null)) {
            throw new RuntimeException('Paketpruefsummen sind ungueltig.');
        }
        $actual = $this->inventory();
        if ($package['files'] !== $actual) {
            throw new RuntimeException('Das Exportpaket ist unvollstaendig oder veraendert.');
        }
        return count($actual);
    }

    private function inventory(): array
    {
        if (is_link($this->root) || !is_dir($this->root)) {
            throw new RuntimeException('Exportverzeichnis fehlt oder ist unsicher.');
        }
        $top = scandir($this->root);
        if ($top === false) {
            throw new RuntimeException('Exportverzeichnis ist nicht lesbar.');
        }
        foreach (array_diff($top, ['.', '..', 'storage', 'uploads', 'package.json']) as $unexpected) {
            throw new RuntimeException('Unerwarteter Eintrag im Exportpaket: ' . $unexpected);
        }
        $files = [];
        foreach (['storage', 'uploads'] as $name) {
            $path = $this->root . '/' . $name;
            if (is_link($path) || !is_dir($path)) {
                throw new RuntimeException('Exportverzeichnis fehlt: ' . $name);
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $entry) {
                if ($entry->isLink()) {
                    throw new RuntimeException('Symbolischer Link im Exportpaket.');
                }
                $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($this->root) + 1));
                if ($entry->isDir()) {
                    $files[$relative] = ['type' => 'directory'];
                    continue;
                }
                if (!$entry->isFile()) {
                    throw new RuntimeException('Nicht unterstuetzter Eintrag im Exportpaket.');
                }
                $hash = hash_file('sha256', $entry->getPathname());
                if ($hash === false) {
                    throw new RuntimeException('Exportdatei konnte nicht geprueft werden: ' . $relative);
                }
                $files[$relative] = ['type' => 'file', 'size' => $entry->getSize(), 'sha256' => $hash];
            }
        }
        ksort($files, SORT_STRING);
        return $files;
    }
}
