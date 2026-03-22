<?php

namespace WebSocket\Server\Cluster;

use Predis\Client;
use Predis\PubSub\Consumer;
use WebSocket\Server\Config\Config;
use WebSocket\Server\Logger\Logger;
use WebSocket\Server\Message\Message;
use WebSocket\Server\Message\MessageRouter;
use WebSocket\Server\Connection\ConnectionManager;

/**
 * RedisCluster - Handles cross-instance communication via Redis Pub/Sub
 * Redis集群管理器 - 通过Redis Pub/Sub实现多实例间的消息同步
 * 支持水平扩展，多个WebSocket服务实例可共享消息
 */
class RedisCluster
{
    private ?Client $redis = null;
    private ConnectionManager $connectionManager;
    private MessageRouter $messageRouter;
    private string $instanceId;
    private bool $isConnected = false;

    // 频道名称
    public const CHANNEL_BROADCAST = 'broadcast';
    public const CHANNEL_GROUP = 'group:';
    public const CHANNEL_USER = 'user:';
    public const CHANNEL_DIRECT = 'direct:';

    public function __construct(ConnectionManager $connectionManager, MessageRouter $messageRouter)
    {
        $this->connectionManager = $connectionManager;
        $this->messageRouter = $messageRouter;
        $this->instanceId = $this->generateInstanceId();
        $this->connect();
    }

    /**
     * Generate unique instance ID
     * 生成唯一实例ID
     * @return string
     */
    private function generateInstanceId(): string
    {
        return 'ws_' . gethostname() . '_' . bin2hex(random_bytes(4));
    }

    /**
     * Connect to Redis
     * 连接到Redis
     */
    private function connect(): void
    {
        try {
            $parameters = [
                'scheme' => 'tcp',
                'host' => Config::REDIS_HOST,
                'port' => Config::REDIS_PORT,
                'database' => Config::REDIS_DATABASE,
            ];

            if (Config::REDIS_PASSWORD) {
                $parameters['password'] = Config::REDIS_PASSWORD;
            }

            $this->redis = new Client($parameters, [
                'timeout' => 5,
                'read_write_timeout' => 0, // Important for pub/sub
            ]);

            $this->redis->connect();
            $this->isConnected = true;

            Logger::info('Connected to Redis server', [
                'host' => Config::REDIS_HOST,
                'port' => Config::REDIS_PORT,
                'instance_id' => $this->instanceId
            ]);
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'Redis connection failed']);
            $this->isConnected = false;
        }
    }

    /**
     * Check if Redis is connected
     * 检查Redis是否连接
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->isConnected && $this->redis !== null;
    }

    /**
     * Get Redis client
     * 获取Redis客户端
     * @return Client|null
     */
    public function getClient(): ?Client
    {
        return $this->redis;
    }

    /**
     * Get instance ID
     * 获取实例ID
     * @return string
     */
    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    /**
     * Publish message to Redis channel
     * 发布消息到Redis频道
     * @param string $channel
     * @param Message $message
     * @param bool $isLocal 是否是本地消息（不需要跨实例发送）
     */
    public function publish(string $channel, Message $message, bool $isLocal = false): void
    {
        if (!$this->isConnected()) {
            return;
        }

        try {
            $payload = [
                'instance_id' => $this->instanceId,
                'is_local' => $isLocal,
                'message' => $message->toArray(),
                'timestamp' => time()
            ];

            $fullChannel = Config::REDIS_CHANNEL_PREFIX . $channel;
            $this->redis->publish($fullChannel, json_encode($payload));

            Logger::debug('Message published to Redis', [
                'channel' => $fullChannel,
                'message_id' => $message->getId(),
                'instance_id' => $this->instanceId
            ]);
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'Failed to publish message to Redis']);
        }
    }

    /**
     * Publish broadcast message
     * 发布广播消息
     * @param Message $message
     */
    public function publishBroadcast(Message $message): void
    {
        $this->publish(self::CHANNEL_BROADCAST, $message);
    }

    /**
     * Publish group message
     * 发布组播消息
     * @param string $groupId
     * @param Message $message
     */
    public function publishGroup(string $groupId, Message $message): void
    {
        $this->publish(self::CHANNEL_GROUP . $groupId, $message);
    }

    /**
     * Publish user message
     * 发布用户消息
     * @param string $userId
     * @param Message $message
     */
    public function publishUser(string $userId, Message $message): void
    {
        $this->publish(self::CHANNEL_USER . $userId, $message);
    }

    /**
     * Publish direct message to specific instance
     * 发布直接消息到特定实例
     * @param string $targetInstanceId
     * @param Message $message
     */
    public function publishDirect(string $targetInstanceId, Message $message): void
    {
        $this->publish(self::CHANNEL_DIRECT . $targetInstanceId, $message);
    }

    /**
     * Subscribe to channels and listen for messages
     * 订阅频道并监听消息（在单独进程中运行）
     */
    public function subscribe(): void
    {
        if (!$this->isConnected()) {
            Logger::error('Cannot subscribe: Redis not connected');
            return;
        }

        try {
            $pubsub = $this->redis->pubSubLoop();

            // 订阅所有相关频道
            $channels = [
                Config::REDIS_CHANNEL_PREFIX . self::CHANNEL_BROADCAST,
                Config::REDIS_CHANNEL_PREFIX . self::CHANNEL_GROUP . '*',
                Config::REDIS_CHANNEL_PREFIX . self::CHANNEL_USER . '*',
                Config::REDIS_CHANNEL_PREFIX . self::CHANNEL_DIRECT . $this->instanceId
            ];

            foreach ($channels as $channel) {
                $pubsub->psubscribe($channel);
            }

            Logger::info('Subscribed to Redis channels', [
                'channels' => $channels,
                'instance_id' => $this->instanceId
            ]);

            /** @var Consumer $pubsub */
            foreach ($pubsub as $message) {
                if ($message->kind === 'pmessage') {
                    $this->handleRedisMessage($message->payload);
                }
            }

            unset($pubsub);
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'Redis subscription error']);
        }
    }

    /**
     * Handle incoming Redis message
     * 处理来自Redis的消息
     * @param string $payload
     */
    private function handleRedisMessage(string $payload): void
    {
        $data = json_decode($payload, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Logger::warning('Invalid Redis message payload', ['payload' => $payload]);
            return;
        }

        // 忽略本地实例发送的消息（防止重复发送）
        if (isset($data['instance_id']) && $data['instance_id'] === $this->instanceId) {
            return;
        }

        // 解析消息
        if (!isset($data['message'])) {
            Logger::warning('Redis message missing message data');
            return;
        }

        $messageData = $data['message'];
        $message = Message::parse(json_encode($messageData));

        if (!$message) {
            Logger::warning('Failed to parse message from Redis');
            return;
        }

        // 在本地实例路由消息
        $this->routeLocalMessage($message);
    }

    /**
     * Route message locally within this instance
     * 在本地实例内路由消息
     * @param Message $message
     */
    private function routeLocalMessage(Message $message): void
    {
        switch ($message->getTargetType()) {
            case Message::TARGET_BROADCAST:
                // 广播给本地所有连接
                $connections = $this->connectionManager->getAllConnections();
                foreach ($connections as $connection) {
                    if ($connection->isConnected()) {
                        $this->messageRouter->sendDirectMessage($message, $connection);
                    }
                }
                break;

            case Message::TARGET_GROUP:
                // 组播给本地组内所有连接
                $groupId = $message->getTargetId();
                if ($groupId) {
                    $connections = $this->connectionManager->getGroupConnections($groupId);
                    foreach ($connections as $connection) {
                        if ($connection->isConnected()) {
                            $this->messageRouter->sendDirectMessage($message, $connection);
                        }
                    }
                }
                break;

            case Message::TARGET_USER:
                // 发送给本地该用户的所有连接
                $userId = $message->getTargetId();
                if ($userId) {
                    $connections = $this->connectionManager->getConnectionsByUserId($userId);
                    foreach ($connections as $connection) {
                        if ($connection->isConnected()) {
                            $this->messageRouter->sendDirectMessage($message, $connection);
                        }
                    }
                }
                break;

            case Message::TARGET_SINGLE:
                // 直接消息 - 检查是否在本地连接中
                $connectionId = $message->getTargetId();
                if ($connectionId) {
                    $connection = $this->connectionManager->getConnectionById($connectionId);
                    if ($connection && $connection->isConnected()) {
                        $this->messageRouter->sendDirectMessage($message, $connection);
                    }
                }
                break;
        }
    }

    /**
     * Store user session data
     * 存储用户会话数据
     * @param string $userId
     * @param array $data
     * @param int $ttl
     */
    public function setUserData(string $userId, array $data, int $ttl = 3600): void
    {
        if (!$this->isConnected()) {
            return;
        }

        try {
            $key = Config::REDIS_CHANNEL_PREFIX . 'user:' . $userId . ':data';
            $this->redis->setex($key, $ttl, json_encode($data));
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'Failed to set user data in Redis']);
        }
    }

    /**
     * Get user session data
     * 获取用户会话数据
     * @param string $userId
     * @return array|null
     */
    public function getUserData(string $userId): ?array
    {
        if (!$this->isConnected()) {
            return null;
        }

        try {
            $key = Config::REDIS_CHANNEL_PREFIX . 'user:' . $userId . ':data';
            $data = $this->redis->get($key);
            return $data ? json_decode($data, true) : null;
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'Failed to get user data from Redis']);
            return null;
        }
    }

    /**
     * Get online users count
     * 获取在线用户数（跨实例）
     * @return int
     */
    public function getOnlineUsersCount(): int
    {
        if (!$this->isConnected()) {
            return $this->connectionManager->getConnectionCount();
        }

        try {
            // 通过Redis统计所有实例的在线用户数
            $key = Config::REDIS_CHANNEL_PREFIX . 'online_users';
            return (int)$this->redis->scard($key);
        } catch (\Exception $e) {
            Logger::logException($e, ['context' => 'Failed to get online users count from Redis']);
            return $this->connectionManager->getConnectionCount();
        }
    }

    /**
     * Close Redis connection
     * 关闭Redis连接
     */
    public function close(): void
    {
        if ($this->redis) {
            $this->redis->disconnect();
            $this->isConnected = false;
            Logger::info('Redis connection closed');
        }
    }
}
