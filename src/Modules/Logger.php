<?php

namespace App\Modules;

use Monolog\Logger as MonologLogger;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RotatingFileHandler;

/**
 * 日志模块
 * 负责记录连接、消息、认证及异常日志
 */
class Logger
{
    private static $instance = null;
    private $logger;

    private function __construct()
    {
        $this->logger = new MonologLogger('websocket');
        $logPath = __DIR__ . '/../../logs/server.log';
        
        // 终端输出
        $this->logger->pushHandler(new StreamHandler('php://stdout', MonologLogger::DEBUG));
        // 文件记录，每日滚动，保留 90 天
        $this->logger->pushHandler(new RotatingFileHandler($logPath, 90, MonologLogger::INFO));
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function info(string $message, array $context = [])
    {
        $this->logger->info($message, $context);
    }

    public function error(string $message, array $context = [])
    {
        $this->logger->error($message, $context);
    }

    public function warning(string $message, array $context = [])
    {
        $this->logger->warning($message, $context);
    }

    public function debug(string $message, array $context = [])
    {
        $this->logger->debug($message, $context);
    }
}
