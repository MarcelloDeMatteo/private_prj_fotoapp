<?php
declare(strict_types=1);

namespace FotoApp;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class PhotoRetention
{
    public function __construct(private PDO $pdo, private string $uploads, private string $quarantine)
    {
    }

    public function run(int $days, bool $dryRun = false): array
    {
        if ($days < 1) {
            throw new RuntimeException('Die Aufbewahrungsdauer muss mindestens einen Tag betragen.');
        }
        if (is_dir($this->quarantine) && count(array_diff(scandir($this->quarantine), ['.', '..'])) > 0) {
            throw new RuntimeException('Quarantaene enthaelt Dateien aus einem unterbrochenen Lauf; manuelle Pruefung erforderlich.');
        }
        $store = new MySqlManifestStore($this->pdo);
        $cutoff = time() - $days * 86400;
        $files = [];
        $invalid = 0;
        foreach ($store->all() as $manifest) {
            foreach ((array)($manifest['photos'] ?? []) as $photo) {
                $name = (string)($photo['file_name'] ?? '');
                $photoId = (string)($photo['photo_id'] ?? '');
                if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+$/D', $name)) {
                    $invalid++;
                    continue;
                }
                $key = strtolower($name);
                if (!isset($files[$key])) {
                    $files[$key] = ['name' => $name, 'eligible' => true, 'refs' => []];
                }
                if ($files[$key]['name'] !== $name || $photoId === '') {
                    $files[$key]['eligible'] = false;
                    $invalid++;
                }
                $date = (string)($photo['created_at'] ?? '');
                $expired = false;
                $validDate = false;
                if (preg_match('/^\d{4}-\d{2}-\d{2}T/', $date)) {
                    try {
                        $created = new DateTimeImmutable($date);
                        $errors = DateTimeImmutable::getLastErrors();
                        $validDate = $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
                        $expired = $validDate && $created->getTimestamp() < $cutoff;
                    } catch (\Exception) {
                        $expired = false;
                    }
                }
                if (!$validDate) {
                    $invalid++;
                }
                if (!$expired) {
                    $files[$key]['eligible'] = false;
                }
                $files[$key]['refs'][] = [(string)($manifest['manifest_id'] ?? ''), $photoId, $name];
            }
        }

        $candidates = [];
        $missing = 0;
        foreach ($files as $item) {
            if (!$item['eligible']) {
                continue;
            }
            $path = $this->uploads . '/' . $item['name'];
            if (!is_file($path) || is_link($path)) {
                $missing++;
                continue;
            }
            $candidates[] = $item;
        }
        $result = ['eligible_files' => count($candidates), 'deleted_files' => 0, 'missing_files' => $missing, 'invalid_references' => $invalid];
        if ($dryRun || $candidates === []) {
            return $result;
        }
        if (!is_dir($this->quarantine) && !mkdir($this->quarantine, 0700, true)) {
            throw new RuntimeException('Quarantaene konnte nicht erstellt werden.');
        }

        $moved = [];
        $committed = false;
        try {
            $this->pdo->beginTransaction();
            $changes = [];
            foreach ($candidates as $item) {
                $source = $this->uploads . '/' . $item['name'];
                $destination = $this->quarantine . '/' . $item['name'];
                if (file_exists($destination) || is_link($destination) || !rename($source, $destination)) {
                    throw new RuntimeException('Foto konnte nicht in Quarantaene verschoben werden: ' . $item['name']);
                }
                $moved[$source] = $destination;
                foreach ($item['refs'] as [$manifestId, $photoId, $name]) {
                    $changes[$manifestId][] = [$photoId, $name];
                }
            }
            foreach ($changes as $manifestId => $refs) {
                $manifest = $store->get($manifestId);
                if ($manifest === null || !isset($manifest['photos']) || !is_array($manifest['photos'])) {
                    throw new RuntimeException('Manifest konnte nicht aktualisiert werden: ' . $manifestId);
                }
                $manifest['photos'] = array_values(array_filter($manifest['photos'], static function ($photo) use ($refs): bool {
                    foreach ($refs as [$id, $name]) {
                        if (($photo['photo_id'] ?? null) === $id && ($photo['file_name'] ?? null) === $name) {
                            return false;
                        }
                    }
                    return true;
                }));
                $store->save($manifest);
            }
            $this->pdo->commit();
            $committed = true;
            foreach ($moved as $destination) {
                if (!unlink($destination)) {
                    throw new RuntimeException('Quarantaenedatei konnte nicht geloescht werden: ' . basename($destination));
                }
                $result['deleted_files']++;
            }
            return $result;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (!$committed) {
                foreach ($moved as $source => $destination) {
                    if (file_exists($destination) && (file_exists($source) || !rename($destination, $source))) {
                        error_log('Foto-Rueckstellung fehlgeschlagen: ' . $destination);
                    }
                }
            }
            throw $error;
        }
    }
}
