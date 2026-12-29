<?php

require '/bridge/autoload.php';

class DemoStatement extends PDOStatement
{
    public static array $trace = [];

    protected function __construct()
    {
        self::$trace[] = $this->queryString;
    }
}

try {
    $db = MysqlSqliteBridge\Engine::open(':memory:');
    $db->query('CREATE TABLE book (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL)');
    $db->query("INSERT INTO book (title) VALUES ('The Odyssey'), ('Frankenstein'), ('Don Quixote')");
    $db->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DemoStatement::class]);
    $before = $db->stats();
    $start = hrtime(true);
    $result = $db->query(file_get_contents('/query.sql'));
    $ms = (hrtime(true) - $start) / 1e6;
    $routes = array_keys(array_filter($db->stats(), fn ($n, $k) => $n > $before[$k], ARRAY_FILTER_USE_BOTH));
    echo json_encode([
        'ms' => $ms, 'routes' => $routes, 'trace' => DemoStatement::$trace,
        'columns' => $result->columns, 'rows' => array_slice($result->rows, 0, 100),
        'affected' => $result->affectedRows,
    ], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
}
