#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * WebSocket服务器启动脚本
 * 
 * 用法: php bin/server.php [options]
 * 
 * 选项:
 *   -h, --host     指定服务器主机地址
 *   -p, --port     指定服务器端口
 *   -d, --daemon   以守护进程模式运行
 *   -c, --config   指定配置文件路径
 *   --help         显示帮助信息
 */

// 自动加载
require_once __DIR__ . '/../vendor/autoload.php';

use Dotenv\Dotenv;
use WebSocketServer\Core\Server;

// 解析命令行参数
$options = getopt('h:p:dc:', ['host:', 'port:', 'daemon', 'config:', 'help']);

// 显示帮助
if (isset($options['help'])) {
    echo <<<HELP
WebSocket服务器启动脚本

用法: php bin/server.php [选项]

选项:
  -h, --host     指定服务器主机地址 (默认: 0.0.0.0)
  -p, --port     指定服务器端口 (默认: 8080)
  -d, --daemon   以守护进程模式运行
  -c, --config   指定配置文件路径 (默认: .env)
  --help         显示此帮助信息

示例:
  php bin/server.php
  php bin/server.php -p 9000
  php bin/server.php -h 127.0.0.1 -p 8080 -d

HELP;
    exit(0);
}

// 加载环境变量
$envPath = $options['c'] ?? $options['config'] ?? __DIR__ . '/../.env';
if (file_exists($envPath)) {
    $dotenv = Dotenv::createImmutable(dirname($envPath));
    $dotenv->safeLoad();
    echo "已加载配置文件: {$envPath}\n";
} else {
    echo "警告: 配置文件不存在: {$envPath}\n";
    echo "将使用默认配置\n";
}

// 构建服务器配置
$config = [];

if (isset($options['h']) || isset($options['host'])) {
    $config['host'] = $options['h'] ?? $options['host'];
}

if (isset($options['p']) || isset($options['port'])) {
    $config['port'] = (int)($options['p'] ?? $options['port']);
}

// 守护进程模式
$daemonMode = isset($options['d']) || isset($options['daemon']);

if ($daemonMode) {
    echo "正在切换到守护进程模式...\n";
    
    // 创建子进程
    $pid = pcntl_fork();
    
    if ($pid === -1) {
        echo "无法创建守护进程\n";
        exit(1);
    } elseif ($pid > 0) {
        // 父进程退出
        echo "守护进程已启动，PID: {$pid}\n";
        exit(0);
    }
    
    // 子进程继续执行
    posix_setsid();
    
    // 关闭标准输入输出
    fclose(STDIN);
    fclose(STDOUT);
    fclose(STDERR);
    
    // 重定向到/dev/null
    $stdIn = fopen('/dev/null', 'r');
    $stdOut = fopen('/dev/null', 'w');
    $stdErr = fopen('/dev/null', 'w');
}

// 创建PID文件
$pidFile = __DIR__ . '/../var/server.pid';
$pidDir = dirname($pidFile);
if (!is_dir($pidDir)) {
    mkdir($pidDir, 0755, true);
}

// 检查是否已有实例在运行
if (file_exists($pidFile)) {
    $oldPid = (int)file_get_contents($pidFile);
    if ($oldPid > 0 && posix_kill($oldPid, 0)) {
        echo "服务器已在运行中，PID: {$oldPid}\n";
        exit(1);
    }
    // 进程不存在，删除过期的PID文件
    unlink($pidFile);
}

// 写入PID文件
file_put_contents($pidFile, getmypid());

// 设置错误处理
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// 设置异常处理
set_exception_handler(function (Throwable $e) {
    echo "未捕获的异常: " . $e->getMessage() . "\n";
    echo "文件: " . $e->getFile() . ":" . $e->getLine() . "\n";
    echo "堆栈跟踪:\n" . $e->getTraceAsString() . "\n";
});

// 信号处理
$server = null;

pcntl_signal(SIGTERM, function () use (&$server) {
    echo "收到SIGTERM信号，正在关闭服务器...\n";
    if ($server) {
        $server->stop();
    }
    exit(0);
});

pcntl_signal(SIGINT, function () use (&$server) {
    echo "收到SIGINT信号，正在关闭服务器...\n";
    if ($server) {
        $server->stop();
    }
    exit(0);
});

// 启动服务器
try {
    echo "正在启动WebSocket服务器...\n";
    
    $server = new Server($config);
    
    $host = $config['host'] ?? $_ENV['WS_HOST'] ?? '0.0.0.0';
    $port = $config['port'] ?? $_ENV['WS_PORT'] ?? 8080;
    $tlsEnabled = filter_var($_ENV['WS_TLS_ENABLED'] ?? false, FILTER_VALIDATE_BOOL);
    
    echo "================================\n";
    echo "WebSocket服务器配置:\n";
    echo "  地址: {$host}:{$port}\n";
    echo "  TLS: " . ($tlsEnabled ? '已启用' : '未启用') . "\n";
    echo "  最大连接数: " . ($_ENV['MAX_TOTAL_CONNECTIONS'] ?? 10000) . "\n";
    echo "  每IP最大连接数: " . ($_ENV['MAX_CONNECTIONS_PER_IP'] ?? 10) . "\n";
    echo "================================\n";
    echo "服务器已启动，按Ctrl+C停止\n\n";
    
    $server->start();
    
} catch (Throwable $e) {
    echo "服务器启动失败: " . $e->getMessage() . "\n";
    
    // 删除PID文件
    if (file_exists($pidFile)) {
        unlink($pidFile);
    }
    
    exit(1);
}

// 清理PID文件
if (file_exists($pidFile)) {
    unlink($pidFile);
}

echo "服务器已停止\n";
