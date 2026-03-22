<?php

namespace WebSocket\Server\Logger;

use Monolog\Logger as MonologLogger;
use Monolog\Handler\StreamHandler;
use Monolog\Formatter\LineFormatter;
use WebSocket\Server\Config\Config;

/**
 * Logger - Centralized logging system
 * 日志管理类 - 集中式日志系统
 * 支持多种日志级别，包含用户行为分析和安全审计功能
 */
class Logger
{
    private static ?MonologLogger $instance = null;

    /**
     * Get logger instance
     * 获取日志实例
     * @return MonologLogger
     */
    public static function getInstance(): MonologLogger
    {
        if (self::$instance === null) {
            self::$instance = self::createLogger();
        }
        return self::$instance;
    }

    /**
     * Create logger instance
     * 创建日志实例
     * @return MonologLogger
     */
    private static function createLogger(): MonologLogger
    {
        $logger = new MonologLogger('websocket');

        // Create log directory if not exists
        $logDir = dirname(Config::LOG_FILE);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        // Format: [2024-01-01 12:00:00] websocket.INFO: Message {"context": "value"} []
        $dateFormat = 'Y-m-d H:i:s';
        $output = "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n";
        $formatter = new LineFormatter($output, $dateFormat);

        $streamHandler = new StreamHandler(Config::LOG_FILE, self::getMonologLevel(Config::LOG_LEVEL));
        $streamHandler->setFormatter($formatter);

        $logger->pushHandler($streamHandler);

        return $logger;
    }

    /**
     * Convert log level string to Monolog constant
     * 转换日志级别为Monolog常量
     * @param string $level
     * @return int
     */
    private static function getMonologLevel(string $level): int
    {
        return match (strtolower($level)) {
            'debug' => MonologLogger::DEBUG,
            'info' => MonologLogger::INFO,
            'warning' => MonologLogger::WARNING,
            'error' => MonologLogger::ERROR,
            default => MonologLogger::INFO,
        };
    }

    /**
     * Log debug message
     * 调试日志
     * @param string $message
     * @param array $context
     */
    public static function debug(string $message, array $context = []): void
    {
        self::getInstance()->debug($message, $context);
    }

    /**
     * Log info message
     * 信息日志
     * @param string $message
     * @param array $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::getInstance()->info($message, $context);
    }

    /**
     * Log warning message
     * 警告日志
     * @param string $message
     * @param array $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::getInstance()->warning($message, $context);
    }

    /**
     * Log error message
     * 错误日志
     * @param string $message
     * @param array $context
     */
    public static function error(string $message, array $context = []): void
    {
        self::getInstance()->error($message, $context);
    }

    /**
     * Log connection event
     * 记录连接事件
     * @param string $connectionId
     * @param string $ip
     * @param int $port
     * @param array $context
     */
    public static function logConnection(string $connectionId, string $ip, int $port, array $context = []): void
    {
        self::info('Client connected', array_merge([
            'connection_id' => $connectionId,
            'ip' => $ip,
            'port' => $port,
            'event' => 'connection',
            'timestamp' => date('Y-m-d H:i:s')
        ], $context));
    }

    /**
     * Log disconnection event
     * 记录断开连接事件
     * @param string $connectionId
     * @param string $reason
     * @param array $context
     */
    public static function logDisconnection(string $connectionId, string $reason = 'unknown', array $context = []): void
    {
        self::info('Client disconnected', array_merge([
            'connection_id' => $connectionId,
            'reason' => $reason,
            'event' => 'disconnection',
            'timestamp' => date('Y-m-d H:i:s')
        ], $context));
    }

    /**
     * Log message event
     * 记录消息事件
     * @param string $connectionId
     * @param string $type
     * @param int $messageSize
     * @param array $context
     */
    public static function logMessage(string $connectionId, string $type, int $messageSize, array $context = []): void
    {
        self::info('Message processed', array_merge([
            'connection_id' => $connectionId,
            'message_type' => $type,
            'message_size' => $messageSize,
            'event' => 'message',
            'timestamp' => date('Y-m-d H:i:s')
        ], $context));
    }

    /**
     * Log authentication event
     * 记录认证事件
     * @param string $connectionId
     * @param bool $success
     * @param string $reason
     * @param array $context
     */
    public static function logAuthentication(string $connectionId, bool $success, string $reason = '', array $context = []): void
    {
        $level = $success ? 'info' : 'warning';
        self::$level('Authentication ' . ($success ? 'successful' : 'failed'), array_merge([
            'connection_id' => $connectionId,
            'success' => $success,
            'reason' => $reason,
            'event' => 'authentication',
            'timestamp' => date('Y-m-d H:i:s')
        ], $context));
    }

    /**
     * Log security event
     * 记录安全事件
     * @param string $type
     * @param string $description
     * @param array $context
     */
    public static function logSecurityEvent(string $type, string $description, array $context = []): void
    {
        self::warning('Security Event: ' . $type, array_merge([
            'security_type' => $type,
            'description' => $description,
            'event' => 'security',
            'timestamp' => date('Y-m-d H:i:s')
        ], $context));
    }

    /**
     * Log performance metrics
     * 记录性能指标
     * @param string $metric
     * @param mixed $value
     * @param array $context
     */
    public static function logMetric(string $metric, mixed $value, array $context = []): void
    {
        self::debug('Performance Metric: ' . $metric, array_merge([
            'metric' => $metric,
            'value' => $value,
            'event' => 'metric',
            'timestamp' => date('Y-m-d H:i:s')
        ], $context));
    }

    /**
     * Log error with exception
     * 记录异常错误
     * @param \Exception $exception
     * @param array $context
     */
    public static function logException(\Exception $exception, array $context = []): void
    {
        self::error('Exception: ' . $exception->getMessage(), array_merge([
            'exception_class' => get_class($exception),
            'exception_code' => $exception->getCode(),
            'exception_file' => $exception->getFile(),
            'exception_line' => $exception->getLine(),
            'exception_trace' => $exception->getTraceAsString(),
            'event' => 'exception',
            'timestamp' => date('Y-m-d H:i:s')
        ], $context));
    }
}
