<?php
declare(strict_types=1);

namespace FotoApp;

use PDO;
use RuntimeException;

final class MySqlConnection
{
    public static function connect(bool $withDatabase = true): PDO
    {
        $host = self::required('FOTOAPP_MYSQL_HOST');
        $database = $withDatabase ? self::required('FOTOAPP_MYSQL_DATABASE') : '';
        $user = self::required('FOTOAPP_MYSQL_USER');
        $password = getenv('FOTOAPP_MYSQL_PASSWORD');
        $port = getenv('FOTOAPP_MYSQL_PORT') ?: '3306';
        if ($password === false) {
            throw new RuntimeException('FOTOAPP_MYSQL_PASSWORD ist nicht gesetzt.');
        }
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
