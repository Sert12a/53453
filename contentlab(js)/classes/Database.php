<?php
declare(strict_types=1);

// Класс отвечает только за подключение к базе данных.
final class Database
{
    private PDO $connection;

    public function __construct()
    {
        // Эти данные нужно сверить с настройками MySQL в Open Server.
        $host = '127.0.1.27';
        $port = 3306;
        $database = 'contentlab';
        $username = 'root';
        $password = '';

        // Формируем строку подключения к MySQL.
        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

        $this->connection = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    // Возвращаем подключение, чтобы другие классы могли выполнять запросы.
    public function getConnection(): PDO
    {
        return $this->connection;
    }
}
