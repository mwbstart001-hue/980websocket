<?php
/**
 * WebSocket Server Entry Point
 * WebSocket服务入口文件
 * 启动服务并配置运行时环境
 */

require_once __DIR__ . '/vendor/autoload.php';

use Ratchet\Server\IoServer;
use Ratchet\Http\HttpServer;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\Loop;
use React\Socket\SocketServer;
use WebSocket\Server\Config\Config;
use WebSocket\Server\Logger\Logger;
use WebSocket\Server\Server\WebSocketServer;

// 错误处理
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/logs/php_errors.log');

// 创建日志目录
if (!is_dir(__DIR__ . '/logs')) {
    mkdir(__DIR__ . '/logs', 0755, true);
}

// 输出启动信息
echo "========================================\n";
echo "PHP WebSocket Server Starting...\n";
echo "========================================\n";
echo "Server: " . Config::SERVER_HOST . ":" . Config::SERVER_PORT . "\n";
echo "WebSocket Path: " . Config::SERVER_WEBSOCKET_PATH . "\n";
echo "TLS Enabled: " . (Config::TLS_ENABLED ? "Yes" : "No") . "\n";
echo "Max Connections: " . Config::MAX_CONNECTIONS . "\n";
echo "========================================\n";

try {
    // 创建事件循环
    $loop = Loop::get();

    // 创建WebSocket服务处理器
    $webSocketServer = new WebSocketServer();

    // 创建HTTP服务器包装器
    $httpServer = new HttpServer(
        new WsServer($webSocketServer)
    );

    // 配置Socket上下文
    $context = [];
    if (Config::TLS_ENABLED) {
        if (!file_exists(Config::TLS_CERT_PATH) || !file_exists(Config::TLS_KEY_PATH)) {
            throw new RuntimeException("TLS certificate or key file not found");
        }
        $context = [
            'tls' => [
                'local_cert' => Config::TLS_CERT_PATH,
                'local_pk' => Config::TLS_KEY_PATH,
                'allow_self_signed' => true, // 在生产环境设为false
                'verify_peer' => false,      // 在生产环境根据需要配置
                'ciphers' => Config::TLS_CIPHERS,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
            ]
        ];
        echo "TLS Configuration: Enabled (wss://)\n";
    } else {
        echo "TLS Configuration: Disabled (ws://)\n";
    }

    // 创建Socket服务器
    $socketServer = new SocketServer(
        Config::SERVER_HOST . ":" . Config::SERVER_PORT,
        $context,
        $loop
    );

    // 创建IO服务器
    $ioServer = new IoServer(
        $httpServer,
        $socketServer,
        $loop
    );

    // 定期检查心跳（每隔30秒）
    $loop->addPeriodicTimer(Config::HEARTBEAT_INTERVAL, function () use ($webSocketServer) {
        $webSocketServer->checkHeartbeats();
        $stats = $webSocketServer->getConnectionManager()->getStats();
        Logger::logMetric('active_connections', $stats['total_connections']);
    });

    // 定期输出统计信息（每隔60秒）
    $loop->addPeriodicTimer(60, function () use ($webSocketServer) {
        $stats = $webSocketServer->getConnectionManager()->getStats();
        echo "[" . date('Y-m-d H:i:s') . "] Stats: " .
            "Connections: " . $stats['total_connections'] . ", " .
            "Users: " . $stats['authenticated_users'] . ", " .
            "Groups: " . $stats['active_groups'] . ", " .
            "Messages: " . $stats['total_messages'] . "\n";
    });

    // 启动Redis订阅（在单独进程中运行以避免阻塞）
    $redisCluster = $webSocketServer->getRedisCluster();
    if ($redisCluster && $redisCluster->isConnected()) {
        echo "Redis Cluster: Connected\n";
        echo "Instance ID: " . $redisCluster->getInstanceId() . "\n";

        // 注意：在生产环境中，Redis订阅应该在单独的进程中运行
        // 这里仅在开发模式下演示
        // $pid = pcntl_fork();
        // if ($pid == 0) {
        //     // 子进程运行Redis订阅
        //     $redisCluster->subscribe();
        //     exit();
        // }
    } else {
        echo "Redis Cluster: Not connected (running in single instance mode)\n";
    }

    echo "========================================\n";
    echo "Server started successfully!\n";
    echo "WebSocket URL: " . (Config::TLS_ENABLED ? "wss" : "ws") . "://" . Config::SERVER_HOST . ":" . Config::SERVER_PORT . Config::SERVER_WEBSOCKET_PATH . "\n";
    echo "========================================\n";

    Logger::info('WebSocket server started successfully', [
        'host' => Config::SERVER_HOST,
        'port' => Config::SERVER_PORT,
        'tls_enabled' => Config::TLS_ENABLED,
        'max_connections' => Config::MAX_CONNECTIONS
    ]);

    // 启动事件循环
    $loop->run();
} catch (\Exception $e) {
    echo "Error starting server: " . $e->getMessage() . "\n";
    Logger::logException($e, ['context' => 'Server startup failed']);
    exit(1);
}
