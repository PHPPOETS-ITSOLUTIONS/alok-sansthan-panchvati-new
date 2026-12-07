<?php

class ReportDatabase
{
    private $connection;
    private $session;

    public function __construct($sessionId, ReportConfig $config)
    {
        $host = $config->get('DB_HOST', 'db');
        $dsn = 'mysql:host=' . $host . ';charset=utf8mb4';
        $port = $config->get('DB_PORT');
        if ($port !== '') {
            $port = filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) {
                throw new RuntimeException('DB_PORT must be a valid TCP port.');
            }
            $dsn .= ';port=' . $port;
        }
        $this->connection = new PDO(
            $dsn,
            $config->get('DB_USER', 'root'),
            $config->get('DB_PASS'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );

        if ($sessionId === null) {
            $rows = $this->rows("
                SELECT TABLE_SCHEMA AS session
                FROM information_schema.TABLES
                WHERE TABLE_NAME = 'stdnt_reg'
                  AND TABLE_TYPE = 'BASE TABLE'
                  AND TABLE_SCHEMA REGEXP '^[0-9]{4}-[0-9]{4}$'
                ORDER BY TABLE_SCHEMA DESC
                LIMIT 1
            ");
        } else {
            $rows = $this->rows('SELECT session FROM fee_session.session WHERE id = ?', [$sessionId]);
        }
        if (!$rows || !preg_match('/\A[0-9]{4}-[0-9]{4}\z/', $rows[0]['session'])) {
            throw new ReportError('Academic session not found.', 404);
        }
        $this->session = $rows[0]['session'];
        try {
            $this->connection->exec('USE `' . $this->session . '`');
        } catch (PDOException $error) {
            if (isset($error->errorInfo[1]) && (int)$error->errorInfo[1] === 1049) {
                throw new ReportError('Academic session not found.', 404);
            }
            throw $error;
        }
    }

    public function session()
    {
        return $this->session;
    }

    public function filterOptions()
    {
        $options = [];
        foreach ([
            'classes' => ['class', 'cls'],
            'sections' => ['section', 'section'],
            'mediums' => ['medium', 'medium'],
            'streams' => ['stream', 'strm'],
        ] as $key => $source) {
            list($table, $column) = $source;
            $options[$key] = array_map(function ($row) {
                return ['id' => (int)$row['id'], 'name' => $row['name']];
            }, $this->rows("SELECT sno AS id, `$column` AS name FROM `$table` ORDER BY name, id"));
        }

        return $options;
    }

    public function rows($sql, array $parameters = [])
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
