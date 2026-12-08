<?php
class Database {
    private static string $host = 'localhost';
    private static string $db   = 'facturacion_electronica';
    private static string $user = 'root'; 
    private static string $pass = 'genesis2003';     

    public static function getConnection(): PDO {
        $dsn = sprintf(
            "mysql:host=%s;dbname=%s;charset=utf8mb4",
            self::$host,
            self::$db
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        return new PDO($dsn, self::$user, self::$pass, $options);
    }
}