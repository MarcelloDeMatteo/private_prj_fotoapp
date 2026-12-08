<?php
declare(strict_types=1);

namespace FotoApp;

use PDO;
use RuntimeException;

final class MySqlConnection
{
    public static function connect(bool $withDatabase = true): PDO
    {
        $host = getenv('FOTOAPP_MYSQL_HOST');
        if ($host === false || $host === '') {
            $path = __DIR__ . '/../storage/data/database.json';
            $json = is_file($path) && !is_link($path) ? file_get_contents($path) : false;
            if ($json === false) {
                throw new RuntimeException('MySQL-Konfiguration fehlt oder ist nicht lesbar.');
            }
            $config = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($config)) {
                throw new RuntimeException('MySQL-Konfiguration ist ungueltig.');
            }
            return self::connectWithConfig($config, $withDatabase);
        }

        $config = [
            'host' => $host,
            'database' => self::required('FOTOAPP_MYSQL_DATABASE'),
            'user' => self::required('FOTOAPP_MYSQL_USER'),
            'password' => getenv('FOTOAPP_MYSQL_PASSWORD'),
            'port' => getenv('FOTOAPP_MYSQL_PORT') ?: '3306',
        ];
        return self::connectWithConfig($config, $withDatabase);
    }

    public static function connectWithConfig(array $config, bool $withDatabase = true): PDO
    {
        foreach (['host', 'database', 'user', 'password', 'port'] as $key) {
            if (!isset($config[$key]) || !is_string($config[$key]) || ($key !== 'password' && $config[$key] === '')) {
                throw new RuntimeException('MySQL-Konfiguration ist unvollstaendig: ' . $key);
            }
        }
        $host = $config['host'];
        $database = $withDatabase ? $config['database'] : '';
        $user = $config['user'];
        $password = $config['password'];
        $port = $config['port'];
        if (strpbrk($host . $database, ";\r\n") !== false || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
            throw new RuntimeException('Ungueltige MySQL-Verbindungsparameter.');
        }

        return new PDO(
            "mysql:host={$host};port={$port};" . ($withDatabase ? "dbname={$database};" : '') . 'charset=utf8mb4',
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    private static function required(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException($name . ' ist nicht gesetzt.');
        }
        return $value;
    }
}
