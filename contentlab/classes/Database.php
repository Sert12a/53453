<?php
declare(strict_types=1);

final class Database
{
    private PDO $connection;

    public function __construct()
    {
        $host = 'MySQL-8.0';
        $database = 'contentlab';
        $username = 'root';
        $password = ''; // Укажите пароль MySQL, если он установлен

        $port = 3306; // Если в Open Server указан другой порт MySQL, замените это значение.
        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
        $this->connection = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public function getConnection(): PDO
    {
        return $this->connection;
    }
}