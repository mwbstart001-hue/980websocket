<?php

declare(strict_types=1);

namespace WebSocketServer\Redis;

use Predis\Client;
use Psr\Log\LoggerInterface;

/**
 * Redis管理器
 *
 * 负责Redis连接管理和消息发布订阅
 * 支持多实例间的消息同步、频道订阅、消息广播等功能
 *
 * @package WebSocketServer\Redis
 */
class RedisManager
{
    /**
     * @var Client|null Redis客户端
     */
    private ?Client $client = null;

    /**
     * @var Client|null 订阅专用客户端
     */
    private ?Client $subscriber = null;

    /**
     * @var LoggerInterface 日志记录器
     */
    private LoggerInterface $logger;

    /**
     * @var array Redis配置
     */
    private array $config;

    /**
     * @var array 订阅回调
     */
    private array $subscribers = [];

    /**
     * @var bool 是否已连接
     */
    private bool $connected = false;

    /**
     * @var string 频道前缀
     */
    private string $channelPrefix;

    /**
     * 构造函数
     *
     * @param LoggerInterface $logger 日志记录器
     */
    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->config = $this->loadConfig();
        $this->channelPrefix = $_ENV['REDIS_CHANNEL_PREFIX'] ?? 'ws:channel:';

        $this->connect();
    }

    /**
     * 加载Redis配置
     *
     * @return array 配置数组
     */
    private function loadConfig(): array
    {
        return [
            'scheme' => 'tcp',
            'host' => $_ENV['REDIS_HOST'] ?? '127.0.0.1',
            'port' => (int)($_ENV['REDIS_PORT'] ?? 6379),
            'password' => $_ENV['REDIS_PASSWORD'] ?? null,
            'database' => (int)($_ENV['REDIS_DB'] ?? 0),
            'timeout' => 5.0,
            'read_write_timeout' => 0,
        ];
    }

    /**
     * 连接到Redis
     *
     * @return bool 连接是否成功
     */
    private function connect(): bool
    {
        try {
            // 创建主客户端
            $this->client = new Client($this->config);
            $this->client->ping();

            // 创建订阅专用客户端
            $subscriberConfig = $this->config;
            $subscriberConfig['read_write_timeout'] = 0;
            $this->subscriber = new Client($subscriberConfig);

            $this->connected = true;

            $this->logger->info('Redis连接成功', [
                'host' => $this->config['host'],
                'port' => $this->config['port'],
            ]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Redis连接失败', [
                'error' => $e->getMessage(),
                'host' => $this->config['host'],
                'port' => $this->config['port'],
            ]);

            $this->connected = false;
            return false;
        }
    }

    /**
     * 重新连接
     *
     * @return bool 重连是否成功
     */
    public function reconnect(): bool
    {
        $this->logger->info('尝试重新连接Redis...');

        // 关闭现有连接
        $this->disconnect();

        // 重新连接
        return $this->connect();
    }

    /**
     * 断开连接
     *
     * @return void
     */
    public function disconnect(): void
    {
        try {
            if ($this->client) {
                $this->client->quit();
                $this->client = null;
            }

            if ($this->subscriber) {
                $this->subscriber->quit();
                $this->subscriber = null;
            }
        } catch (\Exception $e) {
            $this->logger->warning('断开Redis连接时出错', [
                'error' => $e->getMessage(),
            ]);
        }

        $this->connected = false;
    }

    /**
     * 检查连接状态
     *
     * @return bool 是否已连接
     */
    public function isConnected(): bool
    {
        if (!$this->connected || !$this->client) {
            return false;
        }

        try {
            $this->client->ping();
            return true;
        } catch (\Exception $e) {
            $this->connected = false;
            return false;
        }
    }

    /**
     * 发布消息到频道
     *
     * @param string $channel 频道名称
     * @param mixed $message 消息内容
     * @return int 接收消息的客户端数量
     */
    public function publish(string $channel, mixed $message): int
    {
        if (!$this->isConnected()) {
            $this->logger->warning('Redis未连接，无法发布消息');
            return 0;
        }

        try {
            $channelName = $this->getChannelName($channel);
            $payload = is_string($message) ? $message : json_encode($message);

            $result = $this->client->publish($channelName, $payload);

            $this->logger->debug('消息已发布到Redis', [
                'channel' => $channelName,
                'receivers' => $result,
            ]);

            return (int)$result;
        } catch (\Exception $e) {
            $this->logger->error('发布消息失败', [
                'channel' => $channel,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * 订阅频道
     *
     * @param string $channel 频道名称
     * @param callable $callback 消息回调
     * @return bool 订阅是否成功
     */
    public function subscribe(string $channel, callable $callback): bool
    {
        if (!$this->isConnected()) {
            $this->logger->warning('Redis未连接，无法订阅频道');
            return false;
        }

        $channelName = $this->getChannelName($channel);

        // 保存回调
        $this->subscribers[$channelName] = $callback;

        try {
            // 使用异步订阅
            $this->subscriber->pubSubLoop(['subscribe' => $channelName], function ($message) {
                $this->handlePubSubMessage($message);
            });

            $this->logger->info('已订阅频道', ['channel' => $channelName]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('订阅频道失败', [
                'channel' => $channelName,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 取消订阅频道
     *
     * @param string $channel 频道名称
     * @return bool 取消订阅是否成功
     */
    public function unsubscribe(string $channel): bool
    {
        $channelName = $this->getChannelName($channel);

        if (isset($this->subscribers[$channelName])) {
            unset($this->subscribers[$channelName]);
        }

        try {
            if ($this->subscriber) {
                $this->subscriber->unsubscribe($channelName);
            }

            $this->logger->info('已取消订阅频道', ['channel' => $channelName]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('取消订阅频道失败', [
                'channel' => $channelName,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 处理订阅消息
     *
     * @param object $message 订阅消息
     * @return void
     */
    private function handlePubSubMessage(object $message): void
    {
        $channel = $message->channel ?? '';
        $payload = $message->payload ?? '';

        if (!isset($this->subscribers[$channel])) {
            return;
        }

        try {
            // 尝试解析JSON
            $data = json_decode($payload, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $data = $payload;
            }

            // 调用回调
            $callback = $this->subscribers[$channel];
            $callback($data);
        } catch (\Exception $e) {
            $this->logger->error('处理订阅消息失败', [
                'channel' => $channel,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 设置键值对
     *
     * @param string $key 键
     * @param mixed $value 值
     * @param int|null $ttl 过期时间（秒）
     * @return bool 设置是否成功
     */
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        if (!$this->isConnected()) {
            return false;
        }

        try {
            $payload = is_string($value) ? $value : json_encode($value);

            if ($ttl !== null && $ttl > 0) {
                $this->client->setex($key, $ttl, $payload);
            } else {
                $this->client->set($key, $payload);
            }

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Redis设置失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 获取键值
     *
     * @param string $key 键
     * @return mixed 值，不存在返回null
     */
    public function get(string $key): mixed
    {
        if (!$this->isConnected()) {
            return null;
        }

        try {
            $value = $this->client->get($key);

            if ($value === null) {
                return null;
            }

            // 尝试解析JSON
            $decoded = json_decode($value, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
        } catch (\Exception $e) {
            $this->logger->error('Redis获取失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * 删除键
     *
     * @param string $key 键
     * @return bool 删除是否成功
     */
    public function delete(string $key): bool
    {
        if (!$this->isConnected()) {
            return false;
        }

        try {
            $this->client->del($key);
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Redis删除失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 检查键是否存在
     *
     * @param string $key 键
     * @return bool 是否存在
     */
    public function exists(string $key): bool
    {
        if (!$this->isConnected()) {
            return false;
        }

        try {
            return (bool)$this->client->exists($key);
        } catch (\Exception $e) {
            $this->logger->error('Redis检查存在失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 设置过期时间
     *
     * @param string $key 键
     * @param int $seconds 秒数
     * @return bool 设置是否成功
     */
    public function expire(string $key, int $seconds): bool
    {
        if (!$this->isConnected()) {
            return false;
        }

        try {
            return (bool)$this->client->expire($key, $seconds);
        } catch (\Exception $e) {
            $this->logger->error('Redis设置过期失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 添加到集合
     *
     * @param string $key 集合键
     * @param mixed $member 成员
     * @return bool 添加是否成功
     */
    public function sadd(string $key, mixed $member): bool
    {
        if (!$this->isConnected()) {
            return false;
        }

        try {
            $value = is_string($member) ? $member : json_encode($member);
            $this->client->sadd($key, $value);
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Redis集合添加失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 从集合移除
     *
     * @param string $key 集合键
     * @param mixed $member 成员
     * @return bool 移除是否成功
     */
    public function srem(string $key, mixed $member): bool
    {
        if (!$this->isConnected()) {
            return false;
        }

        try {
            $value = is_string($member) ? $member : json_encode($member);
            $this->client->srem($key, $value);
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Redis集合移除失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 获取集合成员
     *
     * @param string $key 集合键
     * @return array 成员列表
     */
    public function smembers(string $key): array
    {
        if (!$this->isConnected()) {
            return [];
        }

        try {
            $members = $this->client->smembers($key);

            // 尝试解析JSON
            $result = [];
            foreach ($members as $member) {
                $decoded = json_decode($member, true);
                $result[] = json_last_error() === JSON_ERROR_NONE ? $decoded : $member;
            }

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('Redis获取集合失败', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * 获取频道名称（添加前缀）
     *
     * @param string $channel 原始频道名
     * @return string 完整频道名
     */
    private function getChannelName(string $channel): string
    {
        return $this->channelPrefix . $channel;
    }

    /**
     * 获取Redis信息
     *
     * @return array Redis服务器信息
     */
    public function getInfo(): array
    {
        if (!$this->isConnected()) {
            return ['status' => 'disconnected'];
        }

        try {
            $info = $this->client->info();
            return [
                'status' => 'connected',
                'server' => $info['Server'] ?? [],
                'clients' => $info['Clients'] ?? [],
                'memory' => $info['Memory'] ?? [],
                'stats' => $info['Stats'] ?? [],
            ];
        } catch (\Exception $e) {
            return [
                'status' => 'error',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * 获取原始Redis客户端
     *
     * @return Client|null Redis客户端
     */
    public function getClient(): ?Client
    {
        return $this->client;
    }
}
