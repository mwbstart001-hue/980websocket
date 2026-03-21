<?php

namespace App\Core;

use Workerman\Connection\TcpConnection;
use App\Modules\Logger;

/**
 * 消息路由模块
 * 根据消息类型分发业务逻辑
 */
class Router
{
    private $handlers = [];
    /** @var array 权限映射 */
    private $permissions = [];

    public function register(string $type, callable $handler, string $requiredRole = 'user')
    {
        $this->handlers[$type] = $handler;
        $this->permissions[$type] = $requiredRole;
    }

    public function dispatch($connection, array $payload)
    {
        $type = $payload['type'] ?? 'unknown';
        
        if (!isset($this->handlers[$type])) {
            $connection->send(json_encode(['error' => "Unknown message type: {$type}"]));
            return;
        }

        // RBAC 检查
        $requiredRole = $this->permissions[$type];
        $userRole = $connection->user['role'] ?? 'guest';

        if ($requiredRole === 'admin' && $userRole !== 'admin') {
            $userId = $connection->user['sub'] ?? 'unknown';
            Logger::getInstance()->warning("越权访问尝试: 用户 [{$userId}] 尝试访问 {$type} (需要 admin)");
            $connection->send(json_encode(['error' => 'Permission denied']));
            return;
        }

        call_user_func($this->handlers[$type], $connection, $payload['data'] ?? []);
    }
}
