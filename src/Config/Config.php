<?php

namespace WebSocket\Server\Config;

/**
 * WebSocket Server Configuration
 * 配置管理类 - 集中管理所有服务配置
 */
class Config
{
    /**
     * JWT Configuration
     * JWT认证配置
     */
    public const JWT_SECRET = 'your-256-bit-secret-key-here-keep-it-safe';
    public const JWT_ALGORITHM = 'HS256';
    public const JWT_EXPIRE_TIME = 300; // 5 minutes in seconds
    public const JWT_REFRESH_EXPIRE_TIME = 86400; // 24 hours

    /**
     * Server Configuration
     * 服务基础配置
     */
    public const SERVER_HOST = '0.0.0.0';
    public const SERVER_PORT = 8080;
    public const SERVER_WEBSOCKET_PATH = '/ws';

    /**
     * TLS/SSL Configuration
     * 安全传输配置 - 生产环境必须启用
     */
    public const TLS_ENABLED = false; // Set to true in production
    public const TLS_CERT_PATH = '/path/to/cert.pem';
    public const TLS_KEY_PATH = '/path/to/key.pem';
    public const TLS_CIPHERS = 'ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-AES256-GCM-SHA384';

    /**
     * Connection Limits
     * 连接限制配置
     */
    public const MAX_CONNECTIONS = 10000;
    public const MAX_CONNECTIONS_PER_IP = 100;
    public const MAX_CONNECTIONS_PER_USER = 10;
    public const CONNECTION_TIMEOUT = 300; // 5 minutes

    /**
     * Rate Limiting
     * 速率限制配置
     */
    public const MAX_MESSAGES_PER_SECOND = 10;
    public const MAX_CONNECTIONS_PER_MINUTE = 100;
    public const MESSAGE_QUEUE_MAX_LENGTH = 1000;

    /**
     * Message Configuration
     * 消息配置
     */
    public const MAX_MESSAGE_SIZE = 1048576; // 1MB in bytes
    public const HEARTBEAT_INTERVAL = 30; // 30 seconds
    public const HEARTBEAT_TIMEOUT = 300; // 5 minutes

    /**
     * Redis Configuration
     * Redis配置 - 用于集群消息同步
     */
    public const REDIS_HOST = '127.0.0.1';
    public const REDIS_PORT = 6379;
    public const REDIS_PASSWORD = null;
    public const REDIS_DATABASE = 0;
    public const REDIS_CHANNEL_PREFIX = 'websocket:';

    /**
     * Security Configuration
     * 安全配置
     */
    public const ENABLE_IP_WHITELIST = false;
    public const IP_WHITELIST = ['127.0.0.1', '::1'];
    public const ENABLE_SQL_INJECTION_PROTECTION = true;
    public const ENABLE_XSS_PROTECTION = true;

    /**
     * Logging Configuration
     * 日志配置
     */
    public const LOG_LEVEL = 'debug'; // debug, info, warning, error
    public const LOG_FILE = __DIR__ . '/../../logs/websocket.log';
    public const LOG_RETENTION_DAYS = 90;

    /**
     * Encryption Configuration
     * 消息加密配置
     */
    public const ENABLE_MESSAGE_ENCRYPTION = false;
    public const ENCRYPTION_KEY = 'your-encryption-key-here-32-chars';
    public const ENCRYPTION_METHOD = 'AES-256-GCM';

    /**
     * Get configuration value by key
     * 获取配置值
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return constant("self::$key") ?? $default;
    }

    /**
     * Get all configuration as array
     * 获取所有配置
     * @return array
     */
    public static function getAll(): array
    {
        $reflection = new \ReflectionClass(__CLASS__);
        return $reflection->getConstants();
    }
}
