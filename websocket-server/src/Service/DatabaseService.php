<?php

declare(strict_types=1);

namespace WebSocketServer\Service;

use WebSocketServer\Config;
use PDO;
use PDOException;
use PDOStatement;

class DatabaseService
{
    private ?PDO $pdo = null;
    private array $config;
    private bool $connected = false;

    public function __construct()
    {
        $this->config = [
            'driver' => Config::getInstance()->get('DB_DRIVER', 'mysql'),
            'host' => Config::getInstance()->get('DB_HOST', '127.0.0.1'),
            'port' => Config::getInstance()->get('DB_PORT', 3306),
            'database' => Config::getInstance()->get('DB_NAME', 'websocket'),
            'username' => Config::getInstance()->get('DB_USER', 'root'),
            'password' => Config::getInstance()->get('DB_PASSWORD', ''),
            'charset' => Config::getInstance()->get('DB_CHARSET', 'utf8mb4'),
        ];
        $this->connect();
    }

    private function connect(): bool
    {
        try {
            $dsn = sprintf(
                '%s:host=%s;port=%d;dbname=%s;charset=%s',
                $this->config['driver'],
                $this->config['host'],
                $this->config['port'],
                $this->config['database'],
                $this->config['charset']
            );

            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$this->config['charset']}",
            ];

            $this->pdo = new PDO(
                $dsn,
                $this->config['username'],
                $this->config['password'],
                $options
            );

            $this->connected = true;
            return true;
        } catch (PDOException $e) {
            $this->connected = false;
            return false;
        }
    }

    public function query(string $sql, array $params = []): PDOStatement
    {
        if (!$this->connected) {
            throw new PDOException('Database not connected');
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $stmt = $this->query($sql, $params);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchAll();
    }

    public function fetchColumn(string $sql, array $params = []): mixed
    {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchColumn();
    }

    public function insert(string $table, array $data): int|string
    {
        if (!$this->connected) {
            return 0;
        }

        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        
        $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";
        
        $this->query($sql, array_values($data));
        return $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, array $where): int
    {
        if (!$this->connected) {
            return 0;
        }

        $setClauses = [];
        foreach (array_keys($data) as $column) {
            $setClauses[] = "{$column} = ?";
        }
        $setClause = implode(', ', $setClauses);

        $whereClauses = [];
        foreach (array_keys($where) as $column) {
            $whereClauses[] = "{$column} = ?";
        }
        $whereClause = implode(' AND ', $whereClauses);

        $sql = "UPDATE {$table} SET {$setClause} WHERE {$whereClause}";
        
        $stmt = $this->query($sql, array_merge(array_values($data), array_values($where)));
        return $stmt->rowCount();
    }

    public function delete(string $table, array $where): int
    {
        if (!$this->connected) {
            return 0;
        }

        $whereClauses = [];
        foreach (array_keys($where) as $column) {
            $whereClauses[] = "{$column} = ?";
        }
        $whereClause = implode(' AND ', $whereClauses);

        $sql = "DELETE FROM {$table} WHERE {$whereClause}";
        
        $stmt = $this->query($sql, array_values($where));
        return $stmt->rowCount();
    }

    public function beginTransaction(): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->pdo->beginTransaction();
    }

    public function commit(): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->pdo->commit();
    }

    public function rollBack(): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->pdo->rollBack();
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function getPdo(): ?PDO
    {
        return $this->pdo;
    }

    public function quote(string $value): string
    {
        if (!$this->connected) {
            return '';
        }

        return $this->pdo->quote($value);
    }

    public function lastInsertId(): int|string
    {
        if (!$this->connected) {
            return 0;
        }

        return $this->pdo->lastInsertId();
    }
}
