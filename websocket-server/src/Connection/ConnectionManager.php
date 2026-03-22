<?php

declare(strict_types=1);

namespace WebSocketServer\Connection;

use React\Socket\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * 连接管理器
 * 
 * 负责管理所有WebSocket连接，包括连接的注册、移除、心跳检测等
 * 支持连接数限制、IP限制、用户连接数限制
 * 
 * @package WebSocketServer\Connection
 */
class ConnectionManager
{
    /**
     * @var array 连接池，key为connectionId，value为连接信息
     */
    private array $connections = [];

    /**
     * @var int 最大总连接数
     */
    private int $maxConnections;

    /**
     * @var int 每IP最大连接数
     */
    private int $maxConnectionsPerIp;

    /**
     * @var LoggerInterface 日志记录器
     */
    private LoggerInterface $logger;

    /**
     * @var int 连接计数器，用于生成唯一ID
     */
    private static int $connectionCounter = 0;

    /**
     * 构造函数
     * 
     * @param int $maxConnections 最大总连接数
     * @param int $maxConnectionsPerIp 每IP最大连接数
     * @param LoggerInterface $logger 日志记录器
     */
    public function __construct(
        int $maxConnections,
        int $maxConnectionsPerIp,
        LoggerInterface $logger
    ) {
        $this->maxConnections = $maxConnections;
        $this->maxConnectionsPerIp = $maxConnectionsPerIp;
        $this->logger = $logger;
    }

    /**
     * 检查是否可以接受新连接
     * 
     * @param string $clientInfo 客户端地址信息
     * @return bool 是否可以接受连接
     */
    public function canAcceptConnection(string $clientInfo): bool
    {
        // 检查总连接数
        if (count($this->connections) >= $this->maxConnections) {
            $this->logger->warning('总连接数达到上限', [
                'current' => count($this->connections),
                'max' => $this->maxConnections,
            ]);
            return false;
        }

        // 检查IP连接数
        $ip = $this->extractIp($clientInfo);
        $ipConnections = $this->countConnectionsByIp($ip);
        
        if ($ipConnections >= $this->maxConnectionsPerIp) {
            $this->logger->warning('单IP连接数达到上限', [
                'ip' => $ip,
                'current' => $ipConnections,
                'max' => $this->maxConnectionsPerIp,
            ]);
            return false;
        }

        return true;
    }

    /**
     * 注册新连接
     * 
     * @param ConnectionInterface $connection React连接对象
     * @return string 生成的连接ID
     */
    public function registerConnection(ConnectionInterface $connection): string
    {
        $connectionId = $this->generateConnectionId();
        $clientInfo = $connection->getRemoteAddress();
        $ip = $this->extractIp($clientInfo);

        $this->connections[$connectionId] = [
            'id' => $connectionId,
            'connection' => $connection,
            'ip' => $ip,
            'client_info' => $clientInfo,
            'connected_at' => time(),
            'last_heartbeat' => time(),
            'handshake_complete' => false,
            'user_id' => null,
            'authenticated' => false,
            'headers' => [],
        ];

        $this->logger->info('连接已注册', [
            'connection_id' => $connectionId,
            'ip' => $ip,
            'total_connections' => count($this->connections),
        ]);

        return $connectionId;
    }

    /**
     * 完成WebSocket握手
     * 
     * @param string $connectionId 连接ID
     * @param array $headers HTTP请求头
     * @return void
     */
    public function completeHandshake(string $connectionId, array $headers): void
    {
        if (!isset($this->connections[$connectionId])) {
            return;
        }

        $this->connections[$connectionId]['handshake_complete'] = true;
        $this->connections[$connectionId]['headers'] = $headers;

        $this->logger->debug('握手完成', ['connection_id' => $connectionId]);
    }

    /**
     * 检查握手是否完成
     * 
     * @param string $connectionId 连接ID
     * @return bool 握手是否完成
     */
    public function isHandshakeComplete(string $connectionId): bool
    {
        return isset($this->connections[$connectionId]) &&
            $this->connections[$connectionId]['handshake_complete'];
    }

    /**
     * 移除连接
     * 
     * @param string $connectionId 连接ID
     * @return void
     */
    public function removeConnection(string $connectionId): void
    {
        if (!isset($this->connections[$connectionId])) {
            return;
        }

        $connection = $this->connections[$connectionId];
        
        // 关闭底层连接
        if ($connection['connection'] instanceof ConnectionInterface) {
            $connection['connection']->close();
        }

        unset($this->connections[$connectionId]);

        $this->logger->info('连接已移除', [
            'connection_id' => $connectionId,
            'ip' => $connection['ip'],
            'duration' => time() - $connection['connected_at'],
            'total_connections' => count($this->connections),
        ]);
    }

    /**
     * 关闭连接
     * 
     * @param string $connectionId 连接ID
     * @param int $code 关闭代码
     * @param string $reason 关闭原因
     * @return void
     */
    public function closeConnection(string $connectionId, int $code = 1000, string $reason = ''): void
    {
        if (!isset($this->connections[$connectionId])) {
            return;
        }

        // 发送关闭帧
        $this->sendCloseFrame($connectionId, $code, $reason);
        
        // 移除连接
        $this->removeConnection($connectionId);
    }

    /**
     * 关闭所有连接
     * 
     * @return void
     */
    public function closeAllConnections(): void
    {
        $connectionIds = array_keys($this->connections);
        
        foreach ($connectionIds as $connectionId) {
            $this->closeConnection($connectionId, 1001, '服务器关闭');
        }

        $this->logger->info('所有连接已关闭', ['count' => count($connectionIds)]);
    }

    /**
     * 发送原始数据
     * 
     * @param string $connectionId 连接ID
     * @param string $data 原始数据
     * @return bool 发送是否成功
     */
    public function sendRaw(string $connectionId, string $data): bool
    {
        if (!isset($this->connections[$connectionId])) {
            return false;
        }

        $connection = $this->connections[$connectionId]['connection'];
        
        if (!$connection instanceof ConnectionInterface) {
            return false;
        }

        $connection->write($data);
        return true;
    }

    /**
     * 发送文本消息
     * 
     * @param string $connectionId 连接ID
     * @param string $message 消息内容
     * @return bool 发送是否成功
     */
    public function sendText(string $connectionId, string $message): bool
    {
        if (!isset($this->connections[$connectionId])) {
            return false;
        }

        $frame = $this->encodeFrame($message, 0x1);
        return $this->sendRaw($connectionId, $frame);
    }

    /**
     * 发送二进制消息
     * 
     * @param string $connectionId 连接ID
     * @param string $data 二进制数据
     * @return bool 发送是否成功
     */
    public function sendBinary(string $connectionId, string $data): bool
    {
        if (!isset($this->connections[$connectionId])) {
            return false;
        }

        $frame = $this->encodeFrame($data, 0x2);
        return $this->sendRaw($connectionId, $frame);
    }

    /**
     * 发送Ping帧
     * 
     * @param string $connectionId 连接ID
     * @return bool 发送是否成功
     */
    public function sendPing(string $connectionId): bool
    {
        if (!isset($this->connections[$connectionId])) {
            return false;
        }

        $frame = $this->encodeFrame('', 0x9);
        return $this->sendRaw($connectionId, $frame);
    }

    /**
     * 发送Pong帧
     * 
     * @param string $connectionId 连接ID
     * @return bool 发送是否成功
     */
    public function sendPong(string $connectionId): bool
    {
        if (!isset($this->connections[$connectionId])) {
            return false;
        }

        $frame = $this->encodeFrame('', 0xA);
        return $this->sendRaw($connectionId, $frame);
    }

    /**
     * 发送关闭帧
     * 
     * @param string $connectionId 连接ID
     * @param int $code 关闭代码
     * @param string $reason 关闭原因
     * @return bool 发送是否成功
     */
    public function sendCloseFrame(string $connectionId, int $code = 1000, string $reason = ''): bool
    {
        if (!isset($this->connections[$connectionId])) {
            return false;
        }

        $payload = pack('n', $code) . $reason;
        $frame = $this->encodeFrame($payload, 0x8);
        return $this->sendRaw($connectionId, $frame);
    }

    /**
     * 编码WebSocket帧
     * 
     * @param string $payload 载荷数据
     * @param int $opcode 操作码
     * @param bool $fin 是否为最后一帧
     * @return string 编码后的帧数据
     */
    private function encodeFrame(string $payload, int $opcode, bool $fin = true): string
    {
        $length = strlen($payload);
        $frame = '';

        // 第一个字节：FIN + RSV + Opcode
        $frame .= chr(($fin ? 0x80 : 0x00) | ($opcode & 0x0F));

        // 第二个字节：MASK + Payload length
        if ($length < 126) {
            $frame .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $frame .= chr(0x80 | 126);
            $frame .= pack('n', $length);
        } else {
            $frame .= chr(0x80 | 127);
            $frame .= pack('J', $length);
        }

        // 生成掩码密钥（服务器发送的数据必须掩码）
        $mask = random_bytes(4);
        $frame .= $mask;

        // 掩码载荷数据
        for ($i = 0; $i < $length; $i++) {
            $frame .= $payload[$i] ^ $mask[$i % 4];
        }

        return $frame;
    }

    /**
     * 更新心跳时间
     * 
     * @param string $connectionId 连接ID
     * @return void
     */
    public function updateHeartbeat(string $connectionId): void
    {
        if (!isset($this->connections[$connectionId])) {
            return;
        }

        $this->connections[$connectionId]['last_heartbeat'] = time();
    }

    /**
     * 检查心跳超时
     * 
     * @param int $timeout 超时时间（秒）
     * @return void
     */
    public function checkHeartbeats(int $timeout): void
    {
        $now = time();
        $timeoutConnections = [];

        foreach ($this->connections as $connectionId => $connection) {
            if (!$connection['handshake_complete']) {
                continue;
            }

            if ($now - $connection['last_heartbeat'] > $timeout) {
                $timeoutConnections[] = $connectionId;
            }
        }

        foreach ($timeoutConnections as $connectionId) {
            $this->logger->info('连接心跳超时', ['connection_id' => $connectionId]);
            $this->closeConnection($connectionId, 1001, '心跳超时');
        }

        if (!empty($timeoutConnections)) {
            $this->logger->info('心跳检查完成', [
                'timeout_count' => count($timeoutConnections),
            ]);
        }
    }

    /**
     * 设置用户认证信息
     * 
     * @param string $connectionId 连接ID
     * @param string $userId 用户ID
     * @return void
     */
    public function setUserId(string $connectionId, string $userId): void
    {
        if (!isset($this->connections[$connectionId])) {
            return;
        }

        $this->connections[$connectionId]['user_id'] = $userId;
        $this->connections[$connectionId]['authenticated'] = true;

        $this->logger->info('用户已认证', [
            'connection_id' => $connectionId,
            'user_id' => $userId,
        ]);
    }

    /**
     * 获取连接信息
     * 
     * @param string $connectionId 连接ID
     * @return array|null 连接信息
     */
    public function getConnection(string $connectionId): ?array
    {
        return $this->connections[$connectionId] ?? null;
    }

    /**
     * 获取所有连接
     * 
     * @return array 所有连接信息
     */
    public function getAllConnections(): array
    {
        return $this->connections;
    }

    /**
     * 获取连接数
     * 
     * @return int 当前连接数
     */
    public function getConnectionCount(): int
    {
        return count($this->connections);
    }

    /**
     * 获取指定用户的所有连接
     * 
     * @param string $userId 用户ID
     * @return array 用户的连接ID列表
     */
    public function getConnectionsByUser(string $userId): array
    {
        $connections = [];
        
        foreach ($this->connections as $connectionId => $connection) {
            if ($connection['user_id'] === $userId) {
                $connections[] = $connectionId;
            }
        }

        return $connections;
    }

    /**
     * 按IP统计连接数
     * 
     * @param string $ip IP地址
     * @return int 该IP的连接数
     */
    private function countConnectionsByIp(string $ip): int
    {
        $count = 0;
        
        foreach ($this->connections as $connection) {
            if ($connection['ip'] === $ip) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 提取IP地址
     * 
     * @param string $clientInfo 客户端地址信息
     * @return string IP地址
     */
    private function extractIp(string $clientInfo): string
    {
        // 处理格式如 "tcp://192.168.1.1:12345" 或 "192.168.1.1:12345"
        $clientInfo = str_replace(['tcp://', 'tls://', 'udp://'], '', $clientInfo);
        
        if (str_contains($clientInfo, ':')) {
            $parts = explode(':', $clientInfo);
            return $parts[0];
        }

        return $clientInfo;
    }

    /**
     * 生成唯一连接ID
     * 
     * @return string 连接ID
     */
    private function generateConnectionId(): string
    {
        return sprintf(
            '%s-%d-%d',
            uniqid('ws', true),
            ++self::$connectionCounter,
            microtime(true) * 10000
        );
    }

    /**
     * 广播消息给所有连接
     * 
     * @param string $message 消息内容
     * @param array $excludeIds 排除的连接ID列表
     * @return int 发送成功的连接数
     */
    public function broadcast(string $message, array $excludeIds = []): int
    {
        $successCount = 0;

        foreach ($this->connections as $connectionId => $connection) {
            if (in_array($connectionId, $excludeIds)) {
                continue;
            }

            if (!$connection['handshake_complete']) {
                continue;
            }

            if ($this->sendText($connectionId, $message)) {
                $successCount++;
            }
        }

        $this->logger->debug('广播消息完成', [
            'success_count' => $successCount,
            'total_count' => count($this->connections),
        ]);

        return $successCount;
    }

    /**
     * 发送消息给指定用户
     * 
     * @param string $userId 用户ID
     * @param string $message 消息内容
     * @return int 发送成功的连接数
     */
    public function sendToUser(string $userId, string $message): int
    {
        $connections = $this->getConnectionsByUser($userId);
        $successCount = 0;

        foreach ($connections as $connectionId) {
            if ($this->sendText($connectionId, $message)) {
                $successCount++;
            }
        }

        return $successCount;
    }
}
