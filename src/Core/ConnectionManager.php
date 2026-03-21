<?php

namespace App\Core;

use Workerman\Connection\TcpConnection;
use App\Modules\Logger;

/**
 * 连接管理模块
 * 维护在线连接状态，处理心跳及断开逻辑
 */
class ConnectionManager
{
    /** @var TcpConnection[] */
    private $connections = [];

    /** @var array 用户 ID 到连接对象的映射 */
    private $userToConnections = [];

    /**
     * 添加连接
     */
    public function add(TcpConnection $connection)
    {
        $this->connections[$connection->id] = $connection;
        $connection->lastMessageTime = time();
    }

    /**
     * 绑定用户 ID
     */
    public function bindUser(int $userId, TcpConnection $connection)
    {
        $connection->userId = $userId;
        $this->userToConnections[$userId][] = $connection->id;
    }

    /**
     * 移除连接
     */
    public function remove(TcpConnection $connection)
    {
        unset($this->connections[$connection->id]);
        if (isset($connection->userId)) {
            $uId = $connection->userId;
            $this->userToConnections[$uId] = array_filter($this->userToConnections[$uId], function($id) use ($connection) {
                return $id !== $connection->id;
            });
            if (empty($this->userToConnections[$uId])) {
                unset($this->userToConnections[$uId]);
            }
        }
    }

    /**
     * 心跳检测，清理异常连接
     */
    public function checkHeartbeat(int $interval)
    {
        $now = time();
        foreach ($this->connections as $connection) {
            if ($now - $connection->lastMessageTime > $interval) {
                Logger::getInstance()->info("连接超时断开: [{$connection->id}]");
                $connection->close();
            }
        }
    }

    /**
     * 获取指定用户的连接
     * @return TcpConnection[]
     */
    public function getConnectionsByUser(int $userId): array
    {
        $conns = [];
        if (isset($this->userToConnections[$userId])) {
            foreach ($this->userToConnections[$userId] as $id) {
                if (isset($this->connections[$id])) {
                    $conns[] = $this->connections[$id];
                }
            }
        }
        return $conns;
    }

    /**
     * 获取所有本地连接
     */
    public function getAll(): array
    {
        return $this->connections;
    }

    /**
     * 获取连接数
     */
    public function getCount(): int
    {
        return count($this->connections);
    }
}
