<?php
declare(strict_types=1);

namespace FotoApp;

final class PhotoRepository
{
    private ?MySqlManifestStore $mysql = null;

    public function __construct()
    {
        if ((getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') === 'mysql') {
            $this->mysql = new MySqlManifestStore(MySqlConnection::connect());
        }
    }

    // ...existing code...
        /**
         * Zählt alle Aufträge (Manifeste) nach Zeitraum.
         * @return array [all, today, yesterday, week]
         */
        public function countOrdersByPeriod(): array
        {
            $all = 0; $today = 0; $yesterday = 0; $week = 0;
            $tz = new \DateTimeZone(date_default_timezone_get());
            $now = new \DateTimeImmutable('now', $tz);
            $dateToday = $now->format('Y-m-d');
            $dateYesterday = $now->modify('-1 day')->format('Y-m-d');
            $weekStart = $now->modify('monday this week')->format('Y-m-d');
            foreach ($this->iterateOrderTimestamps() as $ts) {
                $all++;
                if ($ts === '') continue;
                try {
                    $dt = new \DateTimeImmutable($ts, $tz);
                    $date = $dt->setTimezone($tz)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $date = substr($ts, 0, 10);
                }
                if ($date === $dateToday) $today++;
                if ($date === $dateYesterday) $yesterday++;
                if ($date >= $weekStart && $date <= $dateToday) $week++;
            }
            return [
                'all' => $all,
                'today' => $today,
                'yesterday' => $yesterday,
                'week' => $week
            ];
        }
    public function getManifest(string $manifestId): ?array
    {
        if ($this->mysql !== null) {
            return $this->mysql->get($manifestId);
        }
        $path = $this->manifestPath($manifestId);
        if (!is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    public function saveManifest(array $manifest): void
    {
        if ($this->mysql !== null) {
            $this->mysql->save($manifest);
            return;
        }
        file_put_contents($this->manifestPath($manifest['manifest_id']), json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public function findPhoto(string $manifestId, string $fileName): ?array
    {
        $manifest = $this->getManifest($manifestId);
        if (!$manifest) {
            return null;
        }

        foreach ($manifest['photos'] as $photo) {
            if (($photo['file_name'] ?? '') === $fileName) {
                return $photo;
            }
        }

        return null;
    }

    public function deletePhoto(string $manifestId, string $photoId, PhotoStorage $storage): void
    {
        $manifest = $this->getManifest($manifestId);
        if (!$manifest) {
            return;
        }

        foreach ($manifest['photos'] as $index => $photo) {
            if (($photo['photo_id'] ?? '') !== $photoId) {
                continue;
            }

            $storage->deleteLocalFile((string) $photo['local_path']);
            array_splice($manifest['photos'], $index, 1);
            break;
        }

        $this->saveManifest($manifest);
    }

    public function deleteManifest(string $manifestId, PhotoStorage $storage): void
    {
        $manifest = $this->getManifest($manifestId);
        if (!$manifest) {
            return;
        }

        foreach ((array)($manifest['photos'] ?? []) as $photo) {
            $storage->deleteLocalFile((string)($photo['local_path'] ?? ''));
        }

        if ($this->mysql !== null) {
            $this->mysql->delete($manifestId);
            return;
        }
        $manifestPath = $this->manifestPath($manifestId);
        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }
    }

    public function updatePhoto(string $manifestId, string $photoId, string $newOrder, string $newCategory, array $config, PhotoStorage $storage): void
    {
        $manifest = $this->getManifest($manifestId);
        if (!$manifest) {
            return;
        }

        $categoryCode = $newCategory !== '' ? $newCategory : (string) $manifest['category_code'];
        $categoryLabel = (string)($config['categories'][$categoryCode]['label'] ?? $categoryCode);
        $order = $newOrder !== '' ? $newOrder : (string) $manifest['order_number'];

        foreach ($manifest['photos'] as &$photo) {
            if (($photo['photo_id'] ?? '') !== $photoId) {
                continue;
            }

            $oldPath = (string) $photo['local_path'];
            $extension = pathinfo($oldPath, PATHINFO_EXTENSION) ?: 'jpg';
            $sequence = $photo['sequence'] ?? 1;
            $newFileName = $storage->buildFileName($order, $categoryCode, (int) $sequence, $extension);
            $newPath = APP_UPLOADS . '/' . $newFileName;
            $storage->renameLocalFile($oldPath, $newPath);

            $photo['order_number'] = $order;
            $photo['category_code'] = $categoryCode;
            $photo['category_label'] = $categoryLabel;
            $photo['file_name'] = $newFileName;
            $photo['local_path'] = $newPath;
            $photo['updated_at'] = date('c');
            break;
        }

        $manifest['order_number'] = $order;
        $manifest['category_code'] = $categoryCode;
        $manifest['category_label'] = $categoryLabel;
        $manifest['updated_at'] = date('c');

        $this->saveManifest($manifest);
    }

    public function search(string $query, string $category, string $owner, ?int $ownerId): array
    {
        if ($this->mysql !== null) {
            return $this->mysql->search($query, $category, $owner, $ownerId);
        }
        $queryLower = strtolower($query);
        $ownerLower = strtolower($owner);
        $results = [];
        // Manifeste werden einzeln gestreamt und nur als schlanke Zusammenfassung
        // (ohne photos-Array / search_blob) behalten, sonst läuft der Speicher
        // bei vielen Manifesten voll (memory_limit-Fatal in der Suche).
        foreach ($this->iterateManifests() as $manifest) {
            if ($ownerId !== null && (int)($manifest['user_id'] ?? 0) !== $ownerId) {
                continue;
            }
            if ($category !== '' && ($manifest['category_code'] ?? '') !== $category) {
                continue;
            }
            if ($query !== '' && !str_contains((string)($manifest['order_number'] ?? ''), $query) && !str_contains((string)($manifest['search_blob'] ?? ''), $queryLower)) {
                continue;
            }
            if ($owner !== '' && !str_contains(strtolower((string)($manifest['username'] ?? '')), $ownerLower)) {
                continue;
            }
            $results[] = $this->summarizeManifest($manifest);
        }

        usort($results, static fn (array $a, array $b): int => strcmp((string)($b['updated_at'] ?? $b['created_at'] ?? ''), (string)($a['updated_at'] ?? $a['created_at'] ?? '')));

        return $results;
    }

    public function searchPage(string $query, string $category, string $owner, ?int $ownerId, int $page, int $pageSize = 50): array
    {
        if ($this->mysql !== null) {
            return $this->mysql->search($query, $category, $owner, $ownerId, $page, $pageSize);
        }
        $results = $this->search($query, $category, $owner, $ownerId);
        $groups = [];
        foreach ($results as $result) {
            $key = strtolower((string)($result['order_number'] ?? '') . '|' . (string)($result['user_id'] ?? 0));
            $groups[$key][] = $result;
        }
        $selected = array_slice(array_values($groups), ($page - 1) * $pageSize, $pageSize);
        return [
            'results' => $selected === [] ? [] : array_merge(...$selected),
            'hasNext' => count($groups) > $page * $pageSize,
        ];
    }

    public function recentForUser(?int $userId, bool $todayOnly = false): array
    {
        if ($this->mysql !== null) {
            return $this->mysql->recent($userId, $todayOnly);
        }
        $today = date('Y-m-d');
        $items = [];
        foreach ($this->iterateManifests() as $item) {
            if ($userId !== null && (int)($item['user_id'] ?? 0) !== $userId) {
                continue;
            }
            if ($todayOnly) {
                $timestamp = (string)($item['updated_at'] ?? $item['created_at'] ?? '');
                if (!str_starts_with($timestamp, $today)) {
                    continue;
                }
            }
            $items[] = $this->summarizeManifest($item);
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string)($b['updated_at'] ?? $b['created_at'] ?? ''), (string)($a['updated_at'] ?? $a['created_at'] ?? '')));

        return array_slice($items, 0, 12);
    }

    public function manifestsForGroup(string $orderNumber, string $categoryCode, int $userId, ?string $datePrefix = null): array
    {
        if ($this->mysql !== null) {
            return $this->mysql->group($orderNumber, $categoryCode, $userId, $datePrefix);
        }
        $items = [];
        foreach ($this->iterateManifests() as $item) {
            if ((string)($item['order_number'] ?? '') !== $orderNumber) {
                continue;
            }
            if ($categoryCode !== '' && (string)($item['category_code'] ?? '') !== $categoryCode) {
                continue;
            }
            if ((int)($item['user_id'] ?? 0) !== $userId) {
                continue;
            }
            if ($datePrefix !== null && $datePrefix !== '') {
                $timestamp = (string)($item['updated_at'] ?? $item['created_at'] ?? '');
                if (!str_starts_with($timestamp, $datePrefix)) {
                    continue;
                }
            }

            $items[] = $item;
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string)($b['updated_at'] ?? $b['created_at'] ?? ''), (string)($a['updated_at'] ?? $a['created_at'] ?? '')));

        return $items;
    }

    /**
     * Streamt alle Manifeste einzeln, damit nie alle gleichzeitig im Speicher liegen.
     */
    private function iterateManifests(): \Generator
    {
        if ($this->mysql !== null) {
            yield from $this->mysql->all();
            return;
        }
        $files = glob(APP_MANIFESTS . '/*.json') ?: [];
        foreach ($files as $file) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded)) {
                $decoded['manifest_file'] = basename($file);
                yield $decoded;
            }
        }
    }

    private function iterateOrderTimestamps(): \Generator
    {
        if ($this->mysql !== null) {
            yield from $this->mysql->timestamps();
            return;
        }
        foreach ($this->iterateManifests() as $item) {
            yield (string)($item['updated_at'] ?? $item['created_at'] ?? '');
        }
    }

    /**
     * Schlanke Zusammenfassung eines Manifests für Listen/Suche:
     * nur Metadaten plus photos_count statt des kompletten photos-Arrays.
     */
    private function summarizeManifest(array $manifest): array
    {
        return [
            'manifest_id' => (string)($manifest['manifest_id'] ?? ''),
            'manifest_file' => (string)($manifest['manifest_file'] ?? ''),
            'order_number' => (string)($manifest['order_number'] ?? ''),
            'category_code' => (string)($manifest['category_code'] ?? ''),
            'category_label' => (string)($manifest['category_label'] ?? ''),
            'username' => (string)($manifest['username'] ?? ''),
            'user_id' => (int)($manifest['user_id'] ?? 0),
            'created_at' => (string)($manifest['created_at'] ?? ''),
            'updated_at' => (string)($manifest['updated_at'] ?? ''),
            'photos_count' => count((array)($manifest['photos'] ?? [])),
        ];
    }

    private function manifestPath(string $manifestId): string
    {
        return APP_MANIFESTS . '/' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', $manifestId) . '.json';
    }
}
