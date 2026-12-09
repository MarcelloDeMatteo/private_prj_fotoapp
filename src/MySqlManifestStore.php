<?php
declare(strict_types=1);

namespace FotoApp;

use PDO;
use PDOStatement;
use RuntimeException;

final class MySqlManifestStore
{
    private ?PDOStatement $saveStatement = null;
    private ?PDOStatement $insertStatement = null;

    public function __construct(private PDO $pdo)
    {
    }

    public function save(array $manifest): void
    {
        $this->persist($manifest, true);
    }

    public function insert(array $manifest): void
    {
        $this->persist($manifest, false);
    }

    private function persist(array $manifest, bool $overwrite): void
    {
        $id = (string)($manifest['manifest_id'] ?? '');
        if ($id === '' || !isset($manifest['photos']) || !is_array($manifest['photos'])) {
            throw new RuntimeException('Ungueltiges Manifest.');
        }
        $statement = $overwrite ? $this->saveStatement : $this->insertStatement;
        if ($statement === null) {
            $sql =
                'INSERT INTO manifests (manifest_id, order_number, category_code, category_label, username, user_id, created_at, updated_at, sort_timestamp, search_blob, photos_count, payload)
                 VALUES (:manifest_id, :order_number, :category_code, :category_label, :username, :user_id, :created_at, :updated_at, :sort_timestamp, :search_blob, :photos_count, :payload)';
            if ($overwrite) {
                $sql .= ' ON DUPLICATE KEY UPDATE order_number=VALUES(order_number), category_code=VALUES(category_code), category_label=VALUES(category_label), username=VALUES(username), user_id=VALUES(user_id), created_at=VALUES(created_at), updated_at=VALUES(updated_at), sort_timestamp=VALUES(sort_timestamp), search_blob=VALUES(search_blob), photos_count=VALUES(photos_count), payload=VALUES(payload)';
            }
            $statement = $this->pdo->prepare($sql);
            if ($overwrite) {
                $this->saveStatement = $statement;
            } else {
                $this->insertStatement = $statement;
            }
        }
        $statement->execute([
            'manifest_id' => $id,
            'order_number' => (string)($manifest['order_number'] ?? ''),
            'category_code' => (string)($manifest['category_code'] ?? ''),
            'category_label' => (string)($manifest['category_label'] ?? ''),
            'username' => (string)($manifest['username'] ?? ''),
            'user_id' => (int)($manifest['user_id'] ?? 0),
            'created_at' => (string)($manifest['created_at'] ?? ''),
            'updated_at' => (string)($manifest['updated_at'] ?? ''),
            'sort_timestamp' => (string)($manifest['updated_at'] ?? $manifest['created_at'] ?? ''),
            'search_blob' => (string)($manifest['search_blob'] ?? ''),
            'photos_count' => count($manifest['photos']),
            'payload' => json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    public function get(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM manifests WHERE manifest_id = ?');
        $stmt->execute([$id]);
        $payload = $stmt->fetchColumn();
        return $payload === false ? null : $this->decode($payload);
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM manifests WHERE manifest_id = ?');
        $stmt->execute([$id]);
    }

    public function search(string $query, string $category, string $owner, ?int $ownerId, ?int $page = null, int $pageSize = 50): array
    {
        $where = [];
        $params = [];
        if ($ownerId !== null) {
            $where[] = 'user_id = :user_id';
            $params['user_id'] = $ownerId;
        }
        if ($category !== '') {
            $where[] = 'category_code = :category';
            $params['category'] = $category;
        }
        if ($query !== '') {
            $where[] = '(LOCATE(:query_order, order_number) > 0 OR LOCATE(:query_blob, search_blob) > 0)';
            $params['query_order'] = $query;
            $params['query_blob'] = strtolower($query);
        }
        if ($owner !== '') {
            $where[] = 'LOCATE(:owner, LOWER(username)) > 0';
            $params['owner'] = strtolower($owner);
        }
        if ($page === null) {
            return $this->summaries($where, $params);
        }
        $filter = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $sql = 'SELECT LOWER(order_number) AS order_key, user_id, MAX(sort_timestamp) AS latest FROM manifests'
            . $filter . ' GROUP BY BINARY LOWER(order_number), user_id'
            . ' ORDER BY latest DESC, order_key, user_id LIMIT ' . ($pageSize + 1) . ' OFFSET ' . (($page - 1) * $pageSize);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $groups = $stmt->fetchAll();
        $hasNext = count($groups) > $pageSize;
        $groups = array_slice($groups, 0, $pageSize);
        if ($groups === []) {
            return ['results' => [], 'hasNext' => false];
        }
        $matches = [];
        foreach ($groups as $index => $group) {
            $matches[] = '(BINARY LOWER(order_number) = BINARY :group_order_' . $index . ' AND user_id = :group_user_' . $index . ')';
            $params['group_order_' . $index] = $group['order_key'];
            $params['group_user_' . $index] = $group['user_id'];
        }
        $where[] = '(' . implode(' OR ', $matches) . ')';
        return ['results' => $this->summaries($where, $params), 'hasNext' => $hasNext];
    }

    public function recent(?int $userId, bool $todayOnly): array
    {
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'user_id = :user_id';
            $params['user_id'] = $userId;
        }
        if ($todayOnly) {
            $where[] = 'LEFT(sort_timestamp, 10) = :today';
            $params['today'] = date('Y-m-d');
        }
        return $this->summaries($where, $params, 12);
    }

    public function group(string $orderNumber, string $categoryCode, int $userId, ?string $datePrefix): array
    {
        $sql = 'SELECT payload FROM manifests WHERE order_number = :order_number AND user_id = :user_id';
        $params = ['order_number' => $orderNumber, 'user_id' => $userId];
        if ($categoryCode !== '') {
            $sql .= ' AND category_code = :category';
            $params['category'] = $categoryCode;
        }
        if ($datePrefix !== null && $datePrefix !== '') {
            $sql .= ' AND LEFT(sort_timestamp, CHAR_LENGTH(:prefix_length)) = :prefix_value';
            $params['prefix_length'] = $datePrefix;
            $params['prefix_value'] = $datePrefix;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY sort_timestamp DESC');
        $stmt->execute($params);
        $result = [];
        while (($payload = $stmt->fetchColumn()) !== false) {
            $manifest = $this->decode($payload);
            $manifest['manifest_file'] = $this->fileName((string)$manifest['manifest_id']);
            $result[] = $manifest;
        }
        return $result;
    }

    public function all(): \Generator
    {
        $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $stmt = $this->pdo->query('SELECT payload FROM manifests');
            while (($payload = $stmt->fetchColumn()) !== false) {
                $manifest = $this->decode($payload);
                $manifest['manifest_file'] = $this->fileName((string)$manifest['manifest_id']);
                yield $manifest;
            }
        } finally {
            if (isset($stmt)) {
                $stmt->closeCursor();
            }
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    public function timestamps(): \Generator
    {
        $stmt = $this->pdo->query('SELECT sort_timestamp FROM manifests');
        while (($timestamp = $stmt->fetchColumn()) !== false) {
            yield (string)$timestamp;
        }
    }

    public function maxSequence(string $safeOrder, string $safeCategory): int
    {
        $prefix = 'co_' . $safeOrder . '_' . $safeCategory . '_';
        $stmt = $this->pdo->prepare('SELECT payload FROM manifests WHERE LOCATE(:prefix, LOWER(payload)) > 0');
        $stmt->execute(['prefix' => strtolower($prefix)]);
        $max = 0;
        $pattern = '/^' . preg_quote($prefix, '/') . '(\d+)\.[a-z0-9]+$/iD';
        while (($payload = $stmt->fetchColumn()) !== false) {
            $manifest = $this->decode($payload);
            foreach ((array)($manifest['photos'] ?? []) as $photo) {
                if (preg_match($pattern, (string)($photo['file_name'] ?? ''), $matches)) {
                    $max = max($max, (int)$matches[1]);
                }
            }
        }
        return $max;
    }

    private function summaries(array $where, array $params, ?int $limit = null): array
    {
        $sql = 'SELECT manifest_id, order_number, category_code, category_label, username, user_id, created_at, updated_at, photos_count FROM manifests';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY sort_timestamp DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . $limit;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['manifest_file'] = $this->fileName((string)$row['manifest_id']);
            $row['user_id'] = (int)$row['user_id'];
            $row['photos_count'] = (int)$row['photos_count'];
        }
        return $rows;
    }

    private function decode(string $payload): array
    {
        $manifest = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)) {
            throw new RuntimeException('Ungueltiges Manifest in MySQL.');
        }
        return $manifest;
    }

    private function fileName(string $id): string
    {
        return preg_replace('/[^a-zA-Z0-9_\-]/', '_', $id) . '.json';
    }
}
