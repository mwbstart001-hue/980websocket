<?php

declare(strict_types=1);

namespace WebSocketServer;

class Config
{
    private static ?Config $instance = null;
    private array $config = [];

    private function __construct()
    {
        $this->loadConfig();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function loadConfig(): void
    {
        $envFile = dirname(__DIR__) . '/.env';
        if (file_exists($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                if (strpos($line, '#') === 0) {
                    continue;
                }
                $parts = explode('=', $line, 2);
                if (count($parts) === 2) {
                    $key = trim($parts[0]);
                    $value = trim($parts[1]);
                    $this->config[$key] = $this->parseValue($value);
                }
            }
        }
    }

    private function parseValue(string $value): mixed
    {
        $value = trim($value, '"\'');
        
        if (strtolower($value) === 'true') {
            return true;
        }
        if (strtolower($value) === 'false') {
            return false;
        }
        if (is_numeric($value)) {
            return strpos($value, '.') !== false ? (float)$value : (int)$value;
        }
        return $value;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->config[$key] = $value;
    }

    public function all(): array
    {
        return $this->config;
    }

    public function getServerConfig(): array
    {
        return [
            'host' => $this->get('WS_HOST', '0.0.0.0'),
            'port' => $this->get('WS_PORT', 9501),
            'ssl_port' => $this->get('WS_SSL_PORT', 9502),
            'worker_num' => $this->get('WS_WORKER_NUM', 4),
            'max_connection' => $this->get('WS_MAX_CONNECTION', 10000),
        ];
    }

    public function getJwtConfig(): array
    {
        return [
            'secret' => $this->get('JWT_SECRET', 'default-secret-change-me'),
            'algorithm' => $this->get('JWT_ALGORITHM', 'HS256'),
            'expire' => $this->get('JWT_EXPIRE', 300),
            'refresh_expire' => $this->get('JWT_REFRESH_EXPIRE', 86400),
        ];
    }

    public function getRedisConfig(): array
    {
        return [
            'host' => $this->get('REDIS_HOST', '127.0.0.1'),
            'port' => $this->get('REDIS_PORT', 6379),
            'password' => $this->get('REDIS_PASSWORD', ''),
            'database' => $this->get('REDIS_DATABASE', 0),
            'prefix' => $this->get('REDIS_PREFIX', 'ws:'),
        ];
    }

    public function getSecurityConfig(): array
    {
        return [
            'max_connections_per_ip' => $this->get('SECURITY_MAX_CONNECTIONS_PER_IP', 50),
            'max_message_rate' => $this->get('SECURITY_MAX_MESSAGE_RATE', 10),
            'message_rate_window' => $this->get('SECURITY_MESSAGE_RATE_WINDOW', 1),
            'heartbeat_interval' => $this->get('SECURITY_HEARTBEAT_INTERVAL', 30),
            'heartbeat_timeout' => $this->get('SECURITY_HEARTBEAT_TIMEOUT', 300),
            'max_message_size' => $this->get('SECURITY_MAX_MESSAGE_SIZE', 1048576),
            'ip_whitelist' => $this->parseList($this->get('SECURITY_IP_WHITELIST', '')),
            'ip_blacklist' => $this->parseList($this->get('SECURITY_IP_BLACKLIST', '')),
        ];
    }

    public function getMonitorConfig(): array
    {
        return [
            'enabled' => $this->get('MONITOR_ENABLED', true),
            'log_path' => $this->get('MONITOR_LOG_PATH', 'logs/monitor.log'),
            'log_level' => $this->get('MONITOR_LOG_LEVEL', 'debug'),
            'retention_days' => $this->get('MONITOR_RETENTION_DAYS', 90),
        ];
    }

    private function parseList(string $value): array
    {
        if (empty($value)) {
            return [];
        }
        return array_map('trim', explode(',', $value));
    }
}
