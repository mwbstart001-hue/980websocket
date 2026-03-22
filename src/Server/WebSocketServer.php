<?php

namespace WebSocket\Server\Server;

use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;
use WebSocket\Server\Auth\AuthManager;
use WebSocket\Server\Cluster\RedisCluster;
use WebSocket\Server\Connection\Connection;
use WebSocket\Server\Connection\ConnectionManager;
use WebSocket\Server\Logger\Logger;
use WebSocket\Server\Message\Message;
use WebSocket\Server\Message\MessageRouter;

/**
 * WebSocketServer - Main WebSocket message handler
 * WebSocket服务主处理器 - 实现Ratchet的MessageComponentInterface
 * 整合连接管理、认证、消息路由、安全防护等所有功能
 */
class WebSocketServer implements MessageComponentInterface
{
    private ConnectionManager $connectionManager;
    private MessageRouter $messageRouter;
    private ?RedisCluster $redisCluster = null;
    private array $pendingConnections = []; // 待认证的连接

    // 命令类型
    public const CMD_SUBSCRIBE = 'subscribe';
    public const CMD_UNSUBSCRIBE = 'unsubscribe';
    public const CMD_HEARTBEAT = 'heartbeat';
    public const CMD_GET_STATS = 'get_stats';
    public const CMD_REFRESH_TOKEN = 'refresh_token';

    public function __construct()
    {
        $this->connectionManager = new ConnectionManager();
        $this->messageRouter = new MessageRouter($this->connectionManager);

        // 初始化Redis集群支持（可选）
        try {
            $this->redisCluster = new RedisCluster($this->connectionManager, $this->messageRouter);
        } catch (\Exception $e) {
            Logger::warning('Redis cluster not available, running in single instance mode', [
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * New connection opened
     * 新连接建立
     * @param ConnectionInterface $conn
     */
    public function onOpen(ConnectionInterface $conn): void
    {
        try {
            // 获取HTTP请求头
            $headers = $this->getHeadersFromConnection($conn);
            $ip = $this->getClientIp($conn);
            $userAgent = $headers['User-Agent'] ?? '';

            // 添加连接到管理器
            $connection = $this->connectionManager->addConnection($conn);
            if (!$connection) {
                return; // 连接被拒绝（超过限制或被封禁）
            }

            // 存储连接映射
            $this->pendingConnections[$conn->resourceId] = $connection;

            // 尝试验证连接
            $authPayload = AuthManager::authenticateConnection($headers, $ip, $userAgent);
            if ($authPayload) {
                $this->authenticateConnection($connection, $authPayload);
            } else {
                // 需要客户端发送认证消息
                $this->messageRouter->sendSystemMessage($connection, [
                    'type' => 'auth_required',
                    'message' => 'Please send authentication token'
                ]);
            }
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'onOpen']);
            $conn->close();
        }
    }

    /**
     * Connection closed
     * 连接关闭
     * @param ConnectionInterface $conn
     */
    public function onClose(ConnectionInterface $conn): void
    {
        try {
            $connection = $this->getConnectionByResourceId($conn->resourceId);
            if ($connection) {
                $this->connectionManager->removeConnection($connection, 'client_closed');
                unset($this->pendingConnections[$conn->resourceId]);
            }
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'onClose']);
        }
    }

    /**
     * Connection error
     * 连接错误
     * @param ConnectionInterface $conn
     * @param \Exception $e
     */
    public function onError(ConnectionInterface $conn, \Exception $e): void
    {
        Logger::logException($e, ['context' => 'WebSocket connection error']);

        $connection = $this->getConnectionByResourceId($conn->resourceId);
        if ($connection) {
            $this->connectionManager->removeConnection($connection, 'error: ' . $e->getMessage());
            unset($this->pendingConnections[$conn->resourceId]);
        }

        $conn->close();
    }

    /**
     * Message received
     * 收到消息
     * @param ConnectionInterface $from
     * @param string $msg
     */
    public function onMessage(ConnectionInterface $from, $msg): void
    {
        try {
            $connection = $this->getConnectionByResourceId($from->resourceId);
            if (!$connection) {
                Logger::warning('Message received from unknown connection', ['resource_id' => $from->resourceId]);
                return;
            }

            // 更新最后消息时间
            $connection->updateLastMessage();

            // 检查消息大小限制
            if (strlen($msg) > \WebSocket\Server\Config\Config::MAX_MESSAGE_SIZE) {
                Logger::logSecurityEvent('MESSAGE_TOO_LARGE', 'Message exceeds size limit', [
                    'connection_id' => $connection->getId(),
                    'size' => strlen($msg),
                    'limit' => \WebSocket\Server\Config\Config::MAX_MESSAGE_SIZE
                ]);
                $this->messageRouter->sendError($connection, 'Message too large', 4001);
                return;
            }

            // 检查速率限制
            if ($connection->isRateLimited()) {
                Logger::logSecurityEvent('RATE_LIMIT_EXCEEDED', 'Message rate limit exceeded', [
                    'connection_id' => $connection->getId(),
                    'rate' => $connection->getMessageRate()
                ]);
                $this->messageRouter->sendError($connection, 'Rate limit exceeded', 4002);
                return;
            }

            // 解析消息
            $message = Message::parse($msg);
            if (!$message) {
                $this->messageRouter->sendError($connection, 'Invalid message format', 4000);
                return;
            }

            // 处理心跳消息
            if ($message->getType() === Message::TYPE_HEARTBEAT) {
                $this->handleHeartbeat($connection, $message);
                return;
            }

            // 处理认证消息（如果还未认证）
            if (!$connection->isAuthenticated()) {
                if (!$this->handleAuthentication($connection, $message)) {
                    return;
                }
            }

            // 验证消息签名
            if (!$message->verifySignature()) {
                Logger::logSecurityEvent('INVALID_SIGNATURE', 'Message signature verification failed', [
                    'connection_id' => $connection->getId(),
                    'message_id' => $message->getId()
                ]);
                $this->messageRouter->sendError($connection, 'Invalid message signature', 4003);
                return;
            }

            // 处理命令消息
            if ($message->getType() === Message::TYPE_COMMAND) {
                $this->handleCommand($connection, $message);
                return;
            }

            // 路由消息
            $this->routeMessage($connection, $message);
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'onMessage']);
        }
    }

    /**
     * Authenticate a connection
     * 认证连接
     * @param Connection $connection
     * @param array $authPayload
     */
    private function authenticateConnection(Connection $connection, array $authPayload): void
    {
        $this->connectionManager->authenticateConnection($connection, $authPayload);
        Logger::logAuthentication($connection->getId(), true);

        // 发送认证成功响应
        $this->messageRouter->sendSystemMessage($connection, [
            'type' => 'auth_success',
            'user_id' => $connection->getUserId(),
            'roles' => $authPayload['roles'] ?? [],
            'connection_id' => $connection->getId()
        ]);

        // 从待认证列表移除
        unset($this->pendingConnections[$connection->getConnection()->resourceId]);
    }

    /**
     * Handle authentication message
     * 处理认证消息
     * @param Connection $connection
     * @param Message $message
     * @return bool
     */
    private function handleAuthentication(Connection $connection, Message $message): bool
    {
        $content = $message->getContent();
        if (!is_array($content) || !isset($content['token'])) {
            $this->messageRouter->sendError($connection, 'Authentication token required', 401);
            $connection->close(1008, 'Authentication required');
            return false;
        }

        $ip = $connection->getIp();
        $userAgent = $connection->getMetadata('user_agent', '');
        $authPayload = AuthManager::verifyToken($content['token'], $ip, '');

        if (!$authPayload) {
            Logger::logAuthentication($connection->getId(), false, 'Invalid token');
            $this->messageRouter->sendError($connection, 'Invalid authentication token', 401);
            $connection->close(1008, 'Authentication failed');
            return false;
        }

        $this->authenticateConnection($connection, $authPayload);
        return true;
    }

    /**
     * Handle heartbeat message
     * 处理心跳消息
     * @param Connection $connection
     * @param Message $message
     */
    private function handleHeartbeat(Connection $connection, Message $message): void
    {
        $connection->updateHeartbeat();
        $this->messageRouter->sendAck($connection, $message->getId());
    }

    /**
     * Handle command message
     * 处理命令消息
     * @param Connection $connection
     * @param Message $message
     */
    private function handleCommand(Connection $connection, Message $message): void
    {
        $content = $message->getContent();
        if (!is_array($content) || !isset($content['action'])) {
            $this->messageRouter->sendError($connection, 'Invalid command format', 4000);
            return;
        }

        $action = $content['action'];

        switch ($action) {
            case self::CMD_SUBSCRIBE:
                $this->handleSubscribe($connection, $content);
                break;

            case self::CMD_UNSUBSCRIBE:
                $this->handleUnsubscribe($connection, $content);
                break;

            case self::CMD_GET_STATS:
                $this->handleGetStats($connection);
                break;

            case self::CMD_REFRESH_TOKEN:
                $this->handleRefreshToken($connection, $content);
                break;

            default:
                $this->messageRouter->sendError($connection, "Unknown command: $action", 4004);
                break;
        }

        $this->messageRouter->sendAck($connection, $message->getId());
    }

    /**
     * Handle subscribe command
     * 处理订阅命令
     * @param Connection $connection
     * @param array $content
     */
    private function handleSubscribe(Connection $connection, array $content): void
    {
        if (!isset($content['group'])) {
            $this->messageRouter->sendError($connection, 'Group name required', 4000);
            return;
        }

        $group = $content['group'];
        $this->connectionManager->addToGroup($connection, $group);

        Logger::info('Connection subscribed to group', [
            'connection_id' => $connection->getId(),
            'group' => $group,
            'user_id' => $connection->getUserId()
        ]);
    }

    /**
     * Handle unsubscribe command
     * 处理取消订阅命令
     * @param Connection $connection
     * @param array $content
     */
    private function handleUnsubscribe(Connection $connection, array $content): void
    {
        if (!isset($content['group'])) {
            $this->messageRouter->sendError($connection, 'Group name required', 4000);
            return;
        }

        $group = $content['group'];
        $this->connectionManager->removeFromGroup($connection, $group);

        Logger::info('Connection unsubscribed from group', [
            'connection_id' => $connection->getId(),
            'group' => $group,
            'user_id' => $connection->getUserId()
        ]);
    }

    /**
     * Handle get stats command
     * 处理获取统计信息命令
     * @param Connection $connection
     */
    private function handleGetStats(Connection $connection): void
    {
        $stats = $this->connectionManager->getStats();
        $stats['connection'] = $connection->getStats();

        if ($this->redisCluster) {
            $stats['redis_connected'] = $this->redisCluster->isConnected();
            $stats['instance_id'] = $this->redisCluster->getInstanceId();
        }

        $this->messageRouter->sendSystemMessage($connection, [
            'type' => 'stats',
            'data' => $stats
        ]);
    }

    /**
     * Handle token refresh command
     * 处理令牌刷新命令
     * @param Connection $connection
     * @param array $content
     */
    private function handleRefreshToken(Connection $connection, array $content): void
    {
        if (!isset($content['token'])) {
            $this->messageRouter->sendError($connection, 'Token required', 4000);
            return;
        }

        $newToken = AuthManager::refreshToken($content['token']);
        if (!$newToken) {
            $this->messageRouter->sendError($connection, 'Token refresh failed', 401);
            return;
        }

        $this->messageRouter->sendSystemMessage($connection, [
            'type' => 'token_refreshed',
            'token' => $newToken
        ]);
    }

    /**
     * Route message to destination
     * 路由消息到目标
     * @param Connection $sender
     * @param Message $message
     */
    private function routeMessage(Connection $sender, Message $message): void
    {
        // 本地路由
        $deliveredCount = $this->messageRouter->route($message, $sender);

        // 如果启用了Redis集群，发布到Redis进行跨实例路由
        if ($this->redisCluster && $this->redisCluster->isConnected()) {
            switch ($message->getTargetType()) {
                case Message::TARGET_BROADCAST:
                    $this->redisCluster->publishBroadcast($message);
                    break;

                case Message::TARGET_GROUP:
                    $groupId = $message->getTargetId();
                    if ($groupId) {
                        $this->redisCluster->publishGroup($groupId, $message);
                    }
                    break;

                case Message::TARGET_USER:
                    $userId = $message->getTargetId();
                    if ($userId) {
                        $this->redisCluster->publishUser($userId, $message);
                    }
                    break;
            }
        }

        Logger::debug('Message routed', [
            'message_id' => $message->getId(),
            'type' => $message->getType(),
            'target_type' => $message->getTargetType(),
            'local_deliveries' => $deliveredCount
        ]);
    }

    /**
     * Get headers from Ratchet connection
     * 从Ratchet连接获取请求头
     * @param ConnectionInterface $conn
     * @return array
     */
    private function getHeadersFromConnection(ConnectionInterface $conn): array
    {
        $headers = [];
        if (isset($conn->httpRequest)) {
            $requestHeaders = $conn->httpRequest->getHeaders();
            foreach ($requestHeaders as $name => $values) {
                $headers[$name] = implode(', ', $values);
            }
        }
        return $headers;
    }

    /**
     * Get client IP address
     * 获取客户端IP地址
     * @param ConnectionInterface $conn
     * @return string
     */
    private function getClientIp(ConnectionInterface $conn): string
    {
        $remoteAddr = $conn->remoteAddress ?? '127.0.0.1:0';
        $parts = explode(':', $remoteAddr);
        array_pop($parts);
        return implode(':', $parts);
    }

    /**
     * Get Connection object by resource ID
     * 通过资源ID获取Connection对象
     * @param int $resourceId
     * @return Connection|null
     */
    private function getConnectionByResourceId(int $resourceId): ?Connection
    {
        // 检查所有连接
        foreach ($this->connectionManager->getAllConnections() as $connection) {
            if ($connection->getConnection()->resourceId === $resourceId) {
                return $connection;
            }
        }

        // 检查待认证连接
        return $this->pendingConnections[$resourceId] ?? null;
    }

    /**
     * Check heartbeats and clean up dead connections
     * 检查心跳并清理死连接（需要定期调用）
     */
    public function checkHeartbeats(): void
    {
        $this->connectionManager->checkHeartbeats();
    }

    /**
     * Get connection manager
     * 获取连接管理器
     * @return ConnectionManager
     */
    public function getConnectionManager(): ConnectionManager
    {
        return $this->connectionManager;
    }

    /**
     * Get Redis cluster
     * 获取Redis集群管理器
     * @return RedisCluster|null
     */
    public function getRedisCluster(): ?RedisCluster
    {
        return $this->redisCluster;
    }
}
