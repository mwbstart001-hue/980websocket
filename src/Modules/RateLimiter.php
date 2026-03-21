<?php

namespace App\Modules;

use Predis\Client;

/**
 * 限流模块
 * 基于 Redis 计数器实现
 */
class RateLimiter
{
    private $redis;
    private $config;

    public function __construct(Client $redis)
    {
        $this->redis = $redis;
        $this->config = require __DIR__ . '/../../config/server.php';
    }

    /**
     * 检查单 IP 连接数是否超限
     */
    public function checkConnectionLimit(string $ip): bool
    {
        // 首先检查黑名单
        if ($this->isBlacklisted($ip)) {
            return false;
        }

        $key = "limit:conn:" . $ip;
        $count = $this->redis->get($key);
        return ($count === null || $count < $this->config['max_connections_per_ip']);
    }

    /**
     * 检查单 IP 每分钟连接请求数
     */
    public function checkRequestLimit(string $ip): bool
    {
        $key = "limit:req:" . $ip . ":" . date('Hi');
        $count = $this->redis->incr($key);
        $this->redis->expire($key, 60);
        
        if ($count > $this->config['conn_request_per_minute']) {
            $this->blacklist($ip, 3600); // 超过频率，自动封禁 1 小时
            return false;
        }
        return true;
    }

    /**
     * 检查黑名单
     */
    public function isBlacklisted(string $ip): bool
    {
        return (bool)$this->redis->exists("blacklist:" . $ip);
    }

    /**
     * 加入黑名单
     */
    public function blacklist(string $ip, int $ttl = 3600)
    {
        $this->redis->setex("blacklist:" . $ip, $ttl, 1);
        Logger::getInstance()->warning("IP 已加入黑名单: {$ip}, 持续 {$ttl}s");
    }

    /**
     * 增加连接计数
     */
    public function incrementConnection(string $ip)
    {
        $key = "limit:conn:" . $ip;
        $this->redis->incr($key);
        $this->redis->expire($key, 86400);
    }

    /**
     * 减少连接计数
     */
    public function decrementConnection(string $ip)
    {
        $key = "limit:conn:" . $ip;
        $this->redis->decr($key);
    }

    /**
     * 检查消息速率 (每秒限制)
     */
    public function checkMessageRate(string $connId): bool
    {
        $key = "limit:msg:" . $connId . ":" . time();
        $count = $this->redis->incr($key);
        $this->redis->expire($key, 2);
        return $count <= ($this->config['msg_rate_per_second'] ?? 10);
    }
}
