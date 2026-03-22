<?php

declare(strict_types=1);

use WebSocketServer\Config;
use WebSocketServer\Core\WebSocketServer;
use WebSocketServer\Module\{ConnectionManager, MessageRouter};
use WebSocketServer\Security\{JwtAuth, SecurityManager};
use WebSocketServer\Monitor\MonitorService;
use WebSocketServer\Service\{RedisService, DataProcessor};

require_once __DIR__ . '/../vendor/autoload.php';

if (file_exists(__DIR__ . '/../.env')) {
    $dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
    $dotenv->load();
}

$config = Config::getInstance();

$jwtAuth = new JwtAuth();
$securityManager = new SecurityManager($jwtAuth);
$connectionManager = new ConnectionManager();
$monitorService = new MonitorService();
$dataProcessor = new DataProcessor();
$redisService = null;

try {
    $redisService = new RedisService();
    echo "Redis connected successfully\n";
} catch (Exception $e) {
    echo "Warning: Redis connection failed: {$e->getMessage()}\n";
}

$messageRouter = new MessageRouter($redisService, $connectionManager);

$messageRouter->registerHandler('_send', function (int $fd, array $message) use ($connectionManager) {
    return false;
});

$messageRouter->registerHandler('ping', function (int $fd, array $data) use ($messageRouter) {
    $messageRouter->sendToConnection($fd, [
        'type' => 'pong',
        'timestamp' => time(),
        'data' => $data,
    ]);
});

$messageRouter->registerHandler('echo', function (int $fd, array $data) use ($messageRouter) {
    $messageRouter->sendToConnection($fd, [
        'type' => 'echo',
        'timestamp' => time(),
        'data' => $data['data'] ?? null,
    ]);
});

$messageRouter->registerHandler('broadcast', function (int $fd, array $data) use ($messageRouter, $connectionManager) {
    $message = $data['message'] ?? '';
    $sent = $messageRouter->broadcast([
        'type' => 'broadcast',
        'from' => $fd,
        'message' => $message,
        'timestamp' => time(),
    ], [$fd]);

    $messageRouter->sendToConnection($fd, [
        'type' => 'broadcast_result',
        'sent_count' => $sent,
    ]);
});

$messageRouter->registerHandler('join', function (int $fd, array $data) use ($connectionManager, $messageRouter) {
    $group = $data['group'] ?? null;
    if (!$group) {
        $messageRouter->sendToConnection($fd, [
            'type' => 'error',
            'message' => 'Group name is required',
        ]);
        return;
    }

    $connectionManager->joinGroup($fd, $group);
    $messageRouter->sendToConnection($fd, [
        'type' => 'joined',
        'group' => $group,
        'member_count' => $connectionManager->getGroupCount($group),
    ]);
});

$messageRouter->registerHandler('leave', function (int $fd, array $data) use ($connectionManager, $messageRouter) {
    $group = $data['group'] ?? null;
    if (!$group) {
        $messageRouter->sendToConnection($fd, [
            'type' => 'error',
            'message' => 'Group name is required',
        ]);
        return;
    }

    $connectionManager->leaveGroup($fd, $group);
    $messageRouter->sendToConnection($fd, [
        'type' => 'left',
        'group' => $group,
    ]);
});

$messageRouter->registerHandler('group_message', function (int $fd, array $data) use ($connectionManager, $messageRouter) {
    $group = $data['group'] ?? null;
    $message = $data['message'] ?? '';

    if (!$group) {
        $messageRouter->sendToConnection($fd, [
            'type' => 'error',
            'message' => 'Group name is required',
        ]);
        return;
    }

    $sent = $messageRouter->sendToGroup($group, [
        'type' => 'group_message',
        'group' => $group,
        'from' => $fd,
        'message' => $message,
        'timestamp' => time(),
    ], $fd);

    $messageRouter->sendToConnection($fd, [
        'type' => 'group_message_result',
        'group' => $group,
        'sent_count' => $sent,
    ]);
});

$messageRouter->registerHandler('private_message', function (int $fd, array $data) use ($connectionManager, $messageRouter) {
    $targetFd = $data['target_fd'] ?? null;
    $message = $data['message'] ?? '';

    if (!$targetFd) {
        $messageRouter->sendToConnection($fd, [
            'type' => 'error',
            'message' => 'Target FD is required',
        ]);
        return;
    }

    $success = $messageRouter->sendToConnection((int)$targetFd, [
        'type' => 'private_message',
        'from' => $fd,
        'message' => $message,
        'timestamp' => time(),
    ]);

    $messageRouter->sendToConnection($fd, [
        'type' => 'private_message_result',
        'target_fd' => $targetFd,
        'success' => $success,
    ]);
});

$messageRouter->registerHandler('stats', function (int $fd, array $data) use ($connectionManager, $messageRouter, $monitorService) {
    $stats = $connectionManager->getStatistics();
    $systemStats = $monitorService->getSystemStats();

    $messageRouter->sendToConnection($fd, [
        'type' => 'stats',
        'connections' => $stats,
        'system' => $systemStats,
        'timestamp' => time(),
    ]);
});

$messageRouter->registerHandler('binary', function (int $fd, string $payload) use ($messageRouter) {
    $messageRouter->sendToConnection($fd, [
        'type' => 'binary_ack',
        'size' => strlen($payload),
        'timestamp' => time(),
    ]);
});

$messageRouter->registerMiddleware(function (int $fd, array $data) use ($securityManager, $dataProcessor) {
    if (isset($data['data']) && is_array($data['data'])) {
        $data['data'] = $dataProcessor->sanitize($data['data']);
    }
    return true;
});

$server = new WebSocketServer();
$server->setConnectionManager($connectionManager);
$server->setMessageRouter($messageRouter);
$server->setSecurityManager($securityManager);
$server->setMonitorService($monitorService);

$messageRouter->registerHandler('_send', function (int $fd, array $message) use ($server) {
    return $server->sendMessage($fd, $message);
});

$shutdown = function () use ($server, $monitorService) {
    echo "\nShutting down server...\n";
    $monitorService->flushLogs();
    $server->stop();
};

pcntl_signal(SIGINT, $shutdown);
pcntl_signal(SIGTERM, $shutdown);

echo "Starting WebSocket Server...\n";
echo "Host: " . $config->get('WS_HOST', '0.0.0.0') . "\n";
echo "Port: " . $config->get('WS_PORT', 9501) . "\n";
echo "SSL: " . ($config->get('WS_SSL_ENABLED', false) ? 'Enabled' : 'Disabled') . "\n";
echo "Press Ctrl+C to stop\n\n";

$server->start();
