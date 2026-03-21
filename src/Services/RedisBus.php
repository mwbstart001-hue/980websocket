<?php

namespace App\Services;

use Predis\Client;
use App\Modules\Logger;

/**
 * Redis 消息总线
 * 实现跨进程/跨实例的消息同步 (Pub/Sub)
 */
class RedisBus
{
    private $redis;
    private $onMessageCallback;
    private $channel = 'ws_broadcast';

    public function __construct(Client $redis)
    {
        $this->redis = $redis;
    }

    /**
     * 发布消息到总线
     */
    public function publish(string $type, $data)
    {
        $payload = json_encode([
            'instance_id' => getmypid(), // 用于区分是否是自己发出的
            'type' => $type,
            'data' => $data,
            'timestamp' => microtime(true)
        ]);
        $this->redis->publish($this->channel, $payload);
    }

    /**
     * 订阅并启动监听循环
     * 注意：这通常需要在独立的子程序或非阻塞 I/O 中运行
     */
    public function subscribe(callable $callback)
    {
        $this->onMessageCallback = $callback;
        $pubsub = $this->redis->pubSubLoop();
        $pubsub->subscribe($this->channel);

        foreach ($pubsub as $message) {
            if ($message->kind === 'message') {
                $payload = json_decode($message->payload, true);
                if ($payload && $payload['instance_id'] != getmypid()) {
                    call_user_func($this->onMessageCallback, $payload['type'], $payload['data']);
                }
            }
        }
    }
}
