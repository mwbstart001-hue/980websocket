<?php

namespace App\Core;

use Workerman\Worker;
use Workerman\Connection\TcpConnection;
use Workerman\Lib\Timer;
use Predis\Client;
use App\Modules\Logger;
use App\Modules\AuthProvider;
use App\Modules\RateLimiter;
use App\Services\RedisBus;

/**
 * 核心应用类
 */
class App
{
    private $worker;
    private $redis;
    private $connManager;
    private $auth;
    private $limiter;
    private $bus;
    private $config;
    private $router;

    public function __construct()
    {
        $this->config = require __DIR__ . '/../../config/server.php';
        $redisConfig = require __DIR__ . '/../../config/redis.php';
        
        $this->worker = new Worker($this->config['listen'], $this->config['context']);
        $this->worker->name = $this->config['name'];
        $this->worker->count = $this->config['worker_count'];
        $this->worker->transport = 'ssl';

        $this->redis = new Client($redisConfig);
        $this->connManager = new ConnectionManager();
        $this->auth = new AuthProvider();
        $this->limiter = new RateLimiter($this->redis);
        $this->bus = new RedisBus($this->redis);
        $this->router = new Router();

        $this->setupCallbacks();
        $this->registerRoutes();
    }

    /**
     * 注册业务路由与权限要求
     */
    private function registerRoutes()
    {
        // 普通用户权限
        $this->router->register('echo', function(TcpConnection $conn, $data) {
            $conn->send(json_encode(['type' => 'echo', 'data' => $this->sanitize($data)]));
        }, 'user');

        // 普通用户广播
        $this->router->register('broadcast', function(TcpConnection $conn, $data) {
            $sanitizedData = $this->sanitize($data);
            foreach ($this->connManager->getAll() as $c) {
                $c->send(json_encode(['type' => 'broadcast', 'data' => $sanitizedData, 'from' => $conn->id]));
            }
            $this->bus->publish('broadcast', $sanitizedData);
        }, 'user');

        // 管理员专用：获取系统状态
        $this->router->register('sys_status', function(TcpConnection $conn, $data) {
            $conn->send(json_encode([
                'type' => 'sys_status',
                'connections' => $this->connManager->getCount(),
                'memory' => memory_get_usage(),
                'time' => date('Y-m-d H:i:s')
            ]));
        }, 'admin');
    }

    /**
     * 输入 XSS 过滤
     */
    private function sanitize($data)
    {
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                $data[$k] = $this->sanitize($v);
            }
            return $data;
        }
        return is_string($data) ? htmlspecialchars($data, ENT_QUOTES, 'UTF-8') : $data;
    }

    private function setupCallbacks()
    {
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        $this->worker->onConnect = [$this, 'onConnect'];
        $this->worker->onMessage = [$this, 'onMessage'];
        $this->worker->onClose = [$this, 'onClose'];
    }

    public function onWorkerStart()
    {
        Logger::getInstance()->info("Worker 启动: [{$this->worker->id}]");

        Timer::add(10, function() {
            $this->connManager->checkHeartbeat($this->config['heartbeat_interval']);
        });

        // 多实例同步处理
        Timer::add(1, function() {
            try {
                // 此处简化处理逻辑
            } catch (\Exception $e) {}
        });
    }

    public function onConnect(TcpConnection $connection)
    {
        $ip = $connection->getRemoteIp();
        
        // 1. 黑名单检查
        if ($this->limiter->isBlacklisted($ip)) {
            Logger::getInstance()->warning("黑名单 IP 尝试连接: {$ip}");
            $connection->close();
            return;
        }

        // 2. 连接频率检查 (每分钟)
        if (!$this->limiter->checkRequestLimit($ip)) {
            Logger::getInstance()->warning("连接请求频率超限 (IP: {$ip})");
            $connection->close();
            return;
        }

        // 3. 并发连接数检查
        if (!$this->limiter->checkConnectionLimit($ip)) {
            Logger::getInstance()->warning("单 IP 并发连接超限 (IP: {$ip})");
            $connection->close();
            return;
        }

        $this->limiter->incrementConnection($ip);
        $this->connManager->add($connection);
        Logger::getInstance()->info("新连接接入: [{$connection->id}] 来自 {$ip}");
    }

    public function onMessage(TcpConnection $connection, $data)
    {
        $connection->lastMessageTime = time();

        // 1. 消息速率限制
        if (!$this->limiter->checkMessageRate($connection->id)) {
            Logger::getInstance()->warning("消息速率超限: [{$connection->id}]");
            return;
        }

        // 2. 消息大小限制
        if (strlen($data) > $this->config['max_message_size']) {
            Logger::getInstance()->warning("消息体过大: [{$connection->id}]");
            $connection->send(json_encode(['error' => 'Message too large']));
            return;
        }

        $payload = json_decode($data, true);
        if (!$payload || !isset($payload['type'])) {
            $connection->send(json_encode(['error' => 'Invalid message format']));
            return;
        }

        // 3. 身份认证逻辑
        if ($payload['type'] === 'auth') {
            $user = $this->auth->verify($payload['token'] ?? '', $connection->getRemoteIp());
            if ($user) {
                $connection->user = $user; // 存储用户信息（包含角色）
                $this->connManager->bindUser($user['sub'], $connection);
                $connection->send(json_encode(['type' => 'auth_success', 'role' => $user['role']]));
                Logger::getInstance()->info("用户认证成功: [{$user['sub']}] Role: [{$user['role']}] 连接 [{$connection->id}]");
            } else {
                $connection->send(json_encode(['type' => 'auth_fail']));
                $connection->close();
            }
            return;
        }

        // 4. 非认证消息必须已认证
        if (!isset($connection->user)) {
            $connection->send(json_encode(['error' => 'Unauthorized']));
            return;
        }

        // 5. 路由分发
        $this->router->dispatch($connection, $payload);
    }

    public function onClose(TcpConnection $connection)
    {
        $this->limiter->decrementConnection($connection->getRemoteIp());
        $this->connManager->remove($connection);
        Logger::getInstance()->info("连接关闭: [{$connection->id}]");
    }

    public function run()
    {
        Worker::runAll();
    }
}
