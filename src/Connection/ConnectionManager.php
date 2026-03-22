<?php

namespace WebSocket\Server\Connection;

use Ratchet\ConnectionInterface;
use WebSocket\Server\Config\Config;
use WebSocket\Server\Logger\Logger;

/**
 * ConnectionManager - Manages all WebSocket connections
 * 连接管理器 - 管理所有WebSocket连接，包含连接限制、心跳检测、分组管理
 * 实现单IP连接数限制、单用户连接数限制、总连接数限制
 */
class ConnectionManager
{
    /** @var array<string, Connection> 所有连接 */
    private array $connections = [];

    /** @var array<string, array<string, Connection>> 按IP分组的连接 */
    private array $connectionsByIp = [];

    /** @var array<string, array<string, Connection>> 按用户ID分组的连接 */
    private array $connectionsByUserId = [];

    /** @var array<string, array<string, Connection>> 按组分组的连接 */
    private array $groups = [];

    /** @var array<string, int> IP连接频率计数 */
    private array $connectionFrequency = [];

    /** @var array<string, bool> 封禁IP列表 */
    private array $bannedIps = [];

    /**
     * Add a new connection
     * 添加新连接
     * @param ConnectionInterface $ratchetConnection
     * @return Connection|null
     */
    public function addConnection(ConnectionInterface $ratchetConnection): ?Connection
    {
        $connection = new Connection($ratchetConnection);
        $ip = $connection->getIp();

        // 检查IP是否被封禁
        if ($this->isIpBanned($ip)) {
            Logger::logSecurityEvent('BANNED_IP_CONNECTION', "Connection attempt from banned IP: $ip");
            $connection->close(1008, 'IP address is banned');
            return null;
        }

        // 检查总连接数限制
        if (count($this->connections) >= Config::MAX_CONNECTIONS) {
            Logger::logSecurityEvent('MAX_CONNECTIONS_EXCEEDED', 'Maximum connections limit reached', [
                'current' => count($this->connections),
                'limit' => Config::MAX_CONNECTIONS
            ]);
            $connection->close(1013, 'Server is busy');
            return null;
        }

        // 检查单IP连接数限制
        if (isset($this->connectionsByIp[$ip]) && count($this->connectionsByIp[$ip]) >= Config::MAX_CONNECTIONS_PER_IP) {
            Logger::logSecurityEvent('MAX_IP_CONNECTIONS_EXCEEDED', "Maximum connections per IP exceeded: $ip", [
                'ip' => $ip,
                'count' => count($this->connectionsByIp[$ip])
            ]);
            $connection->close(1013, 'Too many connections from this IP');
            return null;
        }

        // 检查连接频率限制
        if (!$this->checkConnectionFrequency($ip)) {
            Logger::logSecurityEvent('CONNECTION_FREQUENCY_EXCEEDED', "Connection frequency exceeded: $ip", ['ip' => $ip]);
            $connection->close(1013, 'Connection rate limit exceeded');
            return null;
        }

        // 添加连接
        $this->connections[$connection->getId()] = $connection;
        $this->connectionsByIp[$ip][$connection->getId()] = $connection;

        Logger::logConnection($connection->getId(), $ip, $connection->getPort(), [
            'total_connections' => count($this->connections),
            'ip_connections' => count($this->connectionsByIp[$ip])
        ]);

        return $connection;
    }

    /**
     * Remove a connection
     * 移除连接
     * @param Connection $connection
     * @param string $reason
     */
    public function removeConnection(Connection $connection, string $reason = 'unknown'): void
    {
        $connectionId = $connection->getId();
        $ip = $connection->getIp();
        $userId = $connection->getUserId();

        // 从所有组中移除
        foreach ($connection->getGroups() as $group) {
            $this->removeFromGroup($connection, $group);
        }

        // 从主连接列表移除
        unset($this->connections[$connectionId]);

        // 从IP分组移除
        if (isset($this->connectionsByIp[$ip][$connectionId])) {
            unset($this->connectionsByIp[$ip][$connectionId]);
            if (empty($this->connectionsByIp[$ip])) {
                unset($this->connectionsByIp[$ip]);
            }
        }

        // 从用户ID分组移除
        if ($userId && isset($this->connectionsByUserId[$userId][$connectionId])) {
            unset($this->connectionsByUserId[$userId][$connectionId]);
            if (empty($this->connectionsByUserId[$userId])) {
                unset($this->connectionsByUserId[$userId]);
            }
        }

        Logger::logDisconnection($connectionId, $reason, [
            'total_connections' => count($this->connections),
            'duration' => $connection->getDuration(),
            'message_count' => $connection->getMessageCount()
        ]);
    }

    /**
     * Authenticate a connection
     * 认证连接
     * @param Connection $connection
     * @param array $authPayload
     */
    public function authenticateConnection(Connection $connection, array $authPayload): void
    {
        $connection->setAuthenticated($authPayload);
        $userId = $connection->getUserId();

        if ($userId) {
            // 检查单用户连接数限制
            $userConnections = $this->connectionsByUserId[$userId] ?? [];
            if (count($userConnections) >= Config::MAX_CONNECTIONS_PER_USER) {
                // 关闭最早的连接
                $oldestConnection = reset($userConnections);
                if ($oldestConnection) {
                    Logger::info('Closing oldest connection for user due to limit', [
                        'user_id' => $userId,
                        'old_connection_id' => $oldestConnection->getId()
                    ]);
                    $oldestConnection->close(1013, 'Too many concurrent connections');
                    $this->removeConnection($oldestConnection, 'user_connection_limit');
                }
            }

            $this->connectionsByUserId[$userId][$connection->getId()] = $connection;
        }
    }

    /**
     * Add connection to a group
     * 将连接加入组
     * @param Connection $connection
     * @param string $group
     */
    public function addToGroup(Connection $connection, string $group): void
    {
        $connection->addToGroup($group);
        $this->groups[$group][$connection->getId()] = $connection;
    }

    /**
     * Remove connection from a group
     * 将连接从组中移除
     * @param Connection $connection
     * @param string $group
     */
    public function removeFromGroup(Connection $connection, string $group): void
    {
        $connection->removeFromGroup($group);
        if (isset($this->groups[$group][$connection->getId()])) {
            unset($this->groups[$group][$connection->getId()]);
            if (empty($this->groups[$group])) {
                unset($this->groups[$group]);
            }
        }
    }

    /**
     * Get all connections in a group
     * 获取组内所有连接
     * @param string $group
     * @return array<Connection>
     */
    public function getGroupConnections(string $group): array
    {
        return array_values($this->groups[$group] ?? []);
    }

    /**
     * Get connection by ID
     * 通过ID获取连接
     * @param string $connectionId
     * @return Connection|null
     */
    public function getConnectionById(string $connectionId): ?Connection
    {
        return $this->connections[$connectionId] ?? null;
    }

    /**
     * Get connections by user ID
     * 通过用户ID获取连接
     * @param string $userId
     * @return array<Connection>
     */
    public function getConnectionsByUserId(string $userId): array
    {
        return array_values($this->connectionsByUserId[$userId] ?? []);
    }

    /**
     * Get all connections
     * 获取所有连接
     * @return array<Connection>
     */
    public function getAllConnections(): array
    {
        return array_values($this->connections);
    }

    /**
     * Get connection count
     * 获取连接数量
     * @return int
     */
    public function getConnectionCount(): int
    {
        return count($this->connections);
    }

    /**
     * Check connection frequency
     * 检查连接频率
     * @param string $ip
     * @return bool
     */
    private function checkConnectionFrequency(string $ip): bool
    {
        $now = time();
        $windowStart = $now - 60; // 1 minute window

        // 清理旧的记录
        if (isset($this->connectionFrequency[$ip])) {
            $this->connectionFrequency[$ip] = array_filter(
                $this->connectionFrequency[$ip],
                fn($timestamp) => $timestamp > $windowStart
            );
        }

        $this->connectionFrequency[$ip][] = $now;

        return count($this->connectionFrequency[$ip]) <= Config::MAX_CONNECTIONS_PER_MINUTE;
    }

    /**
     * Ban an IP address
     * 封禁IP地址
     * @param string $ip
     * @param int $duration 封禁时长（秒），0为永久
     */
    public function banIp(string $ip, int $duration = 0): void
    {
        $this->bannedIps[$ip] = $duration > 0 ? time() + $duration : -1;
        Logger::logSecurityEvent('IP_BANNED', "IP $ip banned", [
            'ip' => $ip,
            'duration' => $duration > 0 ? $duration : 'permanent',
            'expires_at' => $duration > 0 ? date('Y-m-d H:i:s', time() + $duration) : 'never'
        ]);

        // 断开该IP的所有连接
        if (isset($this->connectionsByIp[$ip])) {
            foreach ($this->connectionsByIp[$ip] as $connection) {
                $connection->close(1008, 'IP address has been banned');
                $this->removeConnection($connection, 'ip_banned');
            }
        }
    }

    /**
     * Unban an IP address
     * 解封IP地址
     * @param string $ip
     */
    public function unbanIp(string $ip): void
    {
        unset($this->bannedIps[$ip]);
        Logger::info("IP $ip unbanned", ['ip' => $ip]);
    }

    /**
     * Check if IP is banned
     * 检查IP是否被封禁
     * @param string $ip
     * @return bool
     */
    public function isIpBanned(string $ip): bool
    {
        if (!isset($this->bannedIps[$ip])) {
            return false;
        }

        $expiry = $this->bannedIps[$ip];
        if ($expiry === -1) {
            return true; // 永久封禁
        }

        if ($expiry < time()) {
            unset($this->bannedIps[$ip]);
            return false;
        }

        return true;
    }

    /**
     * Check for expired heartbeats and clean up
     * 检查过期心跳并清理
     */
    public function checkHeartbeats(): void
    {
        foreach ($this->connections as $connection) {
            if ($connection->isHeartbeatExpired()) {
                Logger::info('Closing connection due to heartbeat timeout', [
                    'connection_id' => $connection->getId(),
                    'last_heartbeat' => date('Y-m-d H:i:s', $connection->getLastHeartbeatAt())
                ]);
                $connection->close(1001, 'Heartbeat timeout');
                $this->removeConnection($connection, 'heartbeat_timeout');
            }
        }
    }

    /**
     * Get server statistics
     * 获取服务器统计信息
     * @return array
     */
    public function getStats(): array
    {
        $totalMessages = array_reduce(
            $this->connections,
            fn($sum, $conn) => $sum + $conn->getMessageCount(),
            0
        );

        return [
            'total_connections' => count($this->connections),
            'unique_ips' => count($this->connectionsByIp),
            'authenticated_users' => count($this->connectionsByUserId),
            'active_groups' => count($this->groups),
            'total_messages' => $totalMessages,
            'banned_ips' => count($this->bannedIps),
            'timestamp' => date('Y-m-d H:i:s')
        ];
    }
}
