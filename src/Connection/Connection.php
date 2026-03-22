<?php

namespace WebSocket\Server\Connection;

use Ratchet\ConnectionInterface;
use WebSocket\Server\Config\Config;

/**
 * Connection - Connection wrapper with metadata
 * 连接包装类 - 包含连接元数据、认证信息、统计数据
 */
class Connection
{
    private ConnectionInterface $connection;
    private string $id;
    private string $ip;
    private int $port;
    private ?array $authPayload = null;
    private bool $isAuthenticated = false;
    private int $connectedAt;
    private int $lastMessageAt;
    private int $lastHeartbeatAt;
    private int $messageCount = 0;
    private array $messageTimestamps = [];
    private array $groups = [];
    private array $metadata = [];

    public function __construct(ConnectionInterface $connection)
    {
        $this->connection = $connection;
        $this->id = $this->generateConnectionId();
        $this->connectedAt = time();
        $this->lastMessageAt = $this->connectedAt;
        $this->lastHeartbeatAt = $this->connectedAt;

        // Parse IP and port from connection
        $remoteAddress = $connection->remoteAddress ?? 'unknown:0';
        [$this->ip, $this->port] = $this->parseRemoteAddress($remoteAddress);
    }

    /**
     * Generate unique connection ID
     * 生成唯一连接ID
     * @return string
     */
    private function generateConnectionId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * Parse remote address to get IP and port
     * 解析远程地址获取IP和端口
     * @param string $remoteAddress
     * @return array
     */
    private function parseRemoteAddress(string $remoteAddress): array
    {
        if (str_contains($remoteAddress, ':')) {
            $parts = explode(':', $remoteAddress);
            $port = (int)array_pop($parts);
            $ip = implode(':', $parts);
            return [$ip, $port];
        }
        return [$remoteAddress, 0];
    }

    /**
     * Get underlying Ratchet connection
     * 获取底层Ratchet连接
     * @return ConnectionInterface
     */
    public function getConnection(): ConnectionInterface
    {
        return $this->connection;
    }

    /**
     * Get connection ID
     * 获取连接ID
     * @return string
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Get client IP address
     * 获取客户端IP地址
     * @return string
     */
    public function getIp(): string
    {
        return $this->ip;
    }

    /**
     * Get client port
     * 获取客户端端口
     * @return int
     */
    public function getPort(): int
    {
        return $this->port;
    }

    /**
     * Get user ID if authenticated
     * 获取用户ID（如果已认证）
     * @return string|null
     */
    public function getUserId(): ?string
    {
        return $this->authPayload['sub'] ?? null;
    }

    /**
     * Get auth payload
     * 获取认证信息
     * @return array|null
     */
    public function getAuthPayload(): ?array
    {
        return $this->authPayload;
    }

    /**
     * Set authentication payload
     * 设置认证信息
     * @param array $payload
     */
    public function setAuthenticated(array $payload): void
    {
        $this->authPayload = $payload;
        $this->isAuthenticated = true;
    }

    /**
     * Check if connection is authenticated
     * 检查连接是否已认证
     * @return bool
     */
    public function isAuthenticated(): bool
    {
        return $this->isAuthenticated;
    }

    /**
     * Get connection timestamp
     * 获取连接时间戳
     * @return int
     */
    public function getConnectedAt(): int
    {
        return $this->connectedAt;
    }

    /**
     * Get connection duration in seconds
     * 获取连接持续时间（秒）
     * @return int
     */
    public function getDuration(): int
    {
        return time() - $this->connectedAt;
    }

    /**
     * Update last message timestamp
     * 更新最后消息时间戳
     */
    public function updateLastMessage(): void
    {
        $this->lastMessageAt = time();
        $this->messageCount++;
        $this->messageTimestamps[] = $this->lastMessageAt;

        // Keep only last 60 seconds of timestamps for rate limiting
        $cutoff = time() - 60;
        $this->messageTimestamps = array_filter(
            $this->messageTimestamps,
            fn($ts) => $ts > $cutoff
        );
    }

    /**
     * Update heartbeat timestamp
     * 更新心跳时间戳
     */
    public function updateHeartbeat(): void
    {
        $this->lastHeartbeatAt = time();
    }

    /**
     * Get last heartbeat timestamp
     * 获取最后心跳时间戳
     * @return int
     */
    public function getLastHeartbeatAt(): int
    {
        return $this->lastHeartbeatAt;
    }

    /**
     * Check if heartbeat is expired
     * 检查心跳是否过期
     * @return bool
     */
    public function isHeartbeatExpired(): bool
    {
        return time() - $this->lastHeartbeatAt > Config::HEARTBEAT_TIMEOUT;
    }

    /**
     * Get message count
     * 获取消息计数
     * @return int
     */
    public function getMessageCount(): int
    {
        return $this->messageCount;
    }

    /**
     * Get current message rate (messages per second)
     * 获取当前消息速率（每秒消息数）
     * @return float
     */
    public function getMessageRate(): float
    {
        if (empty($this->messageTimestamps)) {
            return 0;
        }
        $timeSpan = max(1, time() - min($this->messageTimestamps));
        return count($this->messageTimestamps) / $timeSpan;
    }

    /**
     * Check if message rate exceeds limit
     * 检查消息速率是否超过限制
     * @return bool
     */
    public function isRateLimited(): bool
    {
        return $this->getMessageRate() > Config::MAX_MESSAGES_PER_SECOND;
    }

    /**
     * Get groups this connection is part of
     * 获取连接所属的组
     * @return array
     */
    public function getGroups(): array
    {
        return array_values($this->groups);
    }

    /**
     * Add connection to a group
     * 将连接加入组
     * @param string $group
     */
    public function addToGroup(string $group): void
    {
        $this->groups[$group] = $group;
    }

    /**
     * Remove connection from a group
     * 将连接从组中移除
     * @param string $group
     */
    public function removeFromGroup(string $group): void
    {
        unset($this->groups[$group]);
    }

    /**
     * Check if connection is in a group
     * 检查连接是否在某个组中
     * @param string $group
     * @return bool
     */
    public function isInGroup(string $group): bool
    {
        return isset($this->groups[$group]);
    }

    /**
     * Get metadata value
     * 获取元数据
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function getMetadata(string $key, mixed $default = null): mixed
    {
        return $this->metadata[$key] ?? $default;
    }

    /**
     * Set metadata value
     * 设置元数据
     * @param string $key
     * @param mixed $value
     */
    public function setMetadata(string $key, mixed $value): void
    {
        $this->metadata[$key] = $value;
    }

    /**
     * Send message to this connection
     * 发送消息到当前连接
     * @param string $message
     */
    public function send(string $message): void
    {
        if ($this->connection->isConnected()) {
            $this->connection->send($message);
        }
    }

    /**
     * Close the connection
     * 关闭连接
     * @param int $code
     * @param string $reason
     */
    public function close(int $code = 1000, string $reason = ''): void
    {
        $this->connection->close($code, $reason);
    }

    /**
     * Check if connection is still connected
     * 检查连接是否仍然有效
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->connection->isConnected();
    }

    /**
     * Get connection statistics
     * 获取连接统计信息
     * @return array
     */
    public function getStats(): array
    {
        return [
            'id' => $this->id,
            'ip' => $this->ip,
            'port' => $this->port,
            'user_id' => $this->getUserId(),
            'authenticated' => $this->isAuthenticated,
            'connected_at' => date('Y-m-d H:i:s', $this->connectedAt),
            'duration' => $this->getDuration(),
            'message_count' => $this->messageCount,
            'message_rate' => round($this->getMessageRate(), 2),
            'groups' => $this->getGroups(),
            'last_heartbeat' => date('Y-m-d H:i:s', $this->lastHeartbeatAt)
        ];
    }
}
