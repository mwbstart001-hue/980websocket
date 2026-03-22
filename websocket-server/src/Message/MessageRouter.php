<?php

declare(strict_types=1);

namespace WebSocketServer\Message;

use WebSocketServer\Connection\ConnectionManager;
use WebSocketServer\Auth\AuthManager;
use WebSocketServer\Redis\RedisManager;
use Psr\Log\LoggerInterface;

/**
 * 消息路由器
 * 
 * 负责消息的路由分发，支持点对点、广播、组播等多种消息模式
 * 处理消息协议解析、数据校验、业务逻辑分发
 * 
 * @package WebSocketServer\Message
 */
class MessageRouter
{
    /**
     * @var ConnectionManager 连接管理器
     */
    private ConnectionManager $connectionManager;

    /**
     * @var AuthManager 认证管理器
     */
    private AuthManager $authManager;

    /**
     * @var RedisManager Redis管理器
     */
    private RedisManager $redisManager;

    /**
     * @var LoggerInterface 日志记录器
     */
    private LoggerInterface $logger;

    /**
     * @var array 消息处理器映射表
     */
    private array $handlers = [];

    /**
     * @var array 用户组映射表
     */
    private array $groups = [];

    /**
     * @var array 消息类型定义
     */
    private array $messageTypes = [
        'auth' => 'handleAuth',
        'ping' => 'handlePing',
        'pong' => 'handlePong',
        'message' => 'handleDirectMessage',
        'broadcast' => 'handleBroadcast',
        'join_group' => 'handleJoinGroup',
        'leave_group' => 'handleLeaveGroup',
        'group_message' => 'handleGroupMessage',
        'subscribe' => 'handleSubscribe',
        'unsubscribe' => 'handleUnsubscribe',
    ];

    /**
     * 构造函数
     * 
     * @param ConnectionManager $connectionManager 连接管理器
     * @param AuthManager $authManager 认证管理器
     * @param RedisManager $redisManager Redis管理器
     * @param LoggerInterface $logger 日志记录器
     */
    public function __construct(
        ConnectionManager $connectionManager,
        AuthManager $authManager,
        RedisManager $redisManager,
        LoggerInterface $logger
    ) {
        $this->connectionManager = $connectionManager;
        $this->authManager = $authManager;
        $this->redisManager = $redisManager;
        $this->logger = $logger;

        $this->initializeHandlers();
        $this->initializeRedisSubscriber();
    }

    /**
     * 初始化消息处理器
     * 
     * @return void
     */
    private function initializeHandlers(): void
    {
        foreach ($this->messageTypes as $type => $method) {
            $this->handlers[$type] = [$this, $method];
        }
    }

    /**
     * 初始化Redis订阅
     * 
     * @return void
     */
    private function initializeRedisSubscriber(): void
    {
        // 订阅Redis频道，接收其他实例的消息
        $this->redisManager->subscribe('broadcast', function ($message) {
            $this->handleRedisBroadcast($message);
        });

        $this->redisManager->subscribe('group', function ($message) {
            $this->handleRedisGroupMessage($message);
        });
    }

    /**
     * 路由消息
     * 
     * @param string $connectionId 连接ID
     * @param string $payload 消息内容
     * @return void
     */
    public function route(string $connectionId, string $payload): void
    {
        try {
            // 解析消息
            $message = $this->parseMessage($payload);
            
            if ($message === null) {
                $this->sendError($connectionId, 'INVALID_MESSAGE', '消息格式无效');
                return;
            }

            // 验证消息格式
            if (!$this->validateMessage($message)) {
                $this->sendError($connectionId, 'INVALID_FORMAT', '消息格式校验失败');
                return;
            }

            $type = $message['type'] ?? '';

            // 检查是否需要认证（除了auth类型外都需要认证）
            if ($type !== 'auth' && !$this->isAuthenticated($connectionId)) {
                $this->sendError($connectionId, 'UNAUTHORIZED', '请先进行认证');
                return;
            }

            // 路由到对应的处理器
            if (isset($this->handlers[$type])) {
                $handler = $this->handlers[$type];
                $handler($connectionId, $message);
            } else {
                $this->sendError($connectionId, 'UNKNOWN_TYPE', "未知的消息类型: {$type}");
            }
        } catch (\Exception $e) {
            $this->logger->error('消息路由错误', [
                'connection_id' => $connectionId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendError($connectionId, 'INTERNAL_ERROR', '服务器内部错误');
        }
    }

    /**
     * 解析消息
     * 
     * @param string $payload 原始消息内容
     * @return array|null 解析后的消息数组，解析失败返回null
     */
    private function parseMessage(string $payload): ?array
    {
        // 尝试解析JSON
        $message = json_decode($payload, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->warning('JSON解析失败', [
                'error' => json_last_error_msg(),
                'payload' => substr($payload, 0, 200),
            ]);
            return null;
        }

        return $message;
    }

    /**
     * 验证消息格式
     * 
     * @param array $message 消息数组
     * @return bool 验证是否通过
     */
    private function validateMessage(array $message): bool
    {
        // 必须包含type字段
        if (!isset($message['type']) || !is_string($message['type'])) {
            return false;
        }

        // type必须是允许的字符串
        if (strlen($message['type']) > 50) {
            return false;
        }

        // 验证payload字段（如果存在）
        if (isset($message['payload'])) {
            $payloadSize = strlen(json_encode($message['payload']));
            $maxSize = (int)($_ENV['MAX_MESSAGE_SIZE'] ?? 1048576);
            
            if ($payloadSize > $maxSize) {
                $this->logger->warning('消息payload超过大小限制', [
                    'size' => $payloadSize,
                    'max' => $maxSize,
                ]);
                return false;
            }
        }

        return true;
    }

    /**
     * 检查连接是否已认证
     * 
     * @param string $connectionId 连接ID
     * @return bool 是否已认证
     */
    private function isAuthenticated(string $connectionId): bool
    {
        $connection = $this->connectionManager->getConnection($connectionId);
        return $connection !== null && ($connection['authenticated'] ?? false);
    }

    /**
     * 处理认证消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleAuth(string $connectionId, array $message): void
    {
        $token = $message['token'] ?? '';

        if (empty($token)) {
            $this->sendError($connectionId, 'MISSING_TOKEN', '缺少认证令牌');
            return;
        }

        // 验证JWT令牌
        $result = $this->authManager->validateToken($token);

        if (!$result['valid']) {
            $this->logger->warning('认证失败', [
                'connection_id' => $connectionId,
                'reason' => $result['error'],
            ]);
            $this->sendError($connectionId, 'INVALID_TOKEN', $result['error']);
            return;
        }

        // 检查用户连接数限制
        $userId = $result['user_id'];
        $maxConnectionsPerUser = (int)($_ENV['MAX_CONNECTIONS_PER_USER'] ?? 10);
        $userConnections = $this->connectionManager->getConnectionsByUser($userId);

        if (count($userConnections) >= $maxConnectionsPerUser) {
            $this->sendError($connectionId, 'CONNECTION_LIMIT', '用户连接数达到上限');
            return;
        }

        // 设置用户ID
        $this->connectionManager->setUserId($connectionId, $userId);

        // 发送认证成功响应
        $this->sendSuccess($connectionId, 'auth', [
            'user_id' => $userId,
            'expires_at' => $result['expires_at'],
        ]);

        $this->logger->info('用户认证成功', [
            'connection_id' => $connectionId,
            'user_id' => $userId,
        ]);
    }

    /**
     * 处理Ping消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handlePing(string $connectionId, array $message): void
    {
        // 更新心跳时间
        $this->connectionManager->updateHeartbeat($connectionId);
        
        // 发送Pong响应
        $this->sendSuccess($connectionId, 'pong', [
            'timestamp' => time(),
        ]);
    }

    /**
     * 处理Pong消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handlePong(string $connectionId, array $message): void
    {
        // 更新心跳时间
        $this->connectionManager->updateHeartbeat($connectionId);
    }

    /**
     * 处理点对点消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleDirectMessage(string $connectionId, array $message): void
    {
        $targetUserId = $message['target_user_id'] ?? '';
        $content = $message['content'] ?? '';

        if (empty($targetUserId)) {
            $this->sendError($connectionId, 'MISSING_TARGET', '缺少目标用户ID');
            return;
        }

        // 获取发送者信息
        $connection = $this->connectionManager->getConnection($connectionId);
        $fromUserId = $connection['user_id'] ?? '';

        // 构建消息
        $messageData = [
            'type' => 'message',
            'from_user_id' => $fromUserId,
            'content' => $content,
            'timestamp' => time(),
        ];

        // 发送给目标用户
        $sentCount = $this->connectionManager->sendToUser(
            $targetUserId,
            json_encode($messageData)
        );

        if ($sentCount > 0) {
            $this->sendSuccess($connectionId, 'message', [
                'status' => 'delivered',
                'target_user_id' => $targetUserId,
            ]);
        } else {
            $this->sendError($connectionId, 'USER_OFFLINE', '目标用户不在线');
        }
    }

    /**
     * 处理广播消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleBroadcast(string $connectionId, array $message): void
    {
        $content = $message['content'] ?? '';
        
        // 获取发送者信息
        $connection = $this->connectionManager->getConnection($connectionId);
        $fromUserId = $connection['user_id'] ?? '';

        // 构建消息
        $messageData = [
            'type' => 'broadcast',
            'from_user_id' => $fromUserId,
            'content' => $content,
            'timestamp' => time(),
        ];

        $messageJson = json_encode($messageData);

        // 本地广播
        $localCount = $this->connectionManager->broadcast($messageJson, [$connectionId]);

        // Redis广播到其他实例
        $this->redisManager->publish('broadcast', [
            'exclude_connection_id' => $connectionId,
            'message' => $messageData,
        ]);

        $this->sendSuccess($connectionId, 'broadcast', [
            'local_recipients' => $localCount,
        ]);

        $this->logger->info('广播消息已发送', [
            'from_user_id' => $fromUserId,
            'local_recipients' => $localCount,
        ]);
    }

    /**
     * 处理加入组消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleJoinGroup(string $connectionId, array $message): void
    {
        $groupId = $message['group_id'] ?? '';

        if (empty($groupId)) {
            $this->sendError($connectionId, 'MISSING_GROUP_ID', '缺少组ID');
            return;
        }

        // 验证组ID格式
        if (!$this->validateGroupId($groupId)) {
            $this->sendError($connectionId, 'INVALID_GROUP_ID', '组ID格式无效');
            return;
        }

        // 添加到组
        if (!isset($this->groups[$groupId])) {
            $this->groups[$groupId] = [];
        }

        $this->groups[$groupId][$connectionId] = true;

        $this->sendSuccess($connectionId, 'join_group', [
            'group_id' => $groupId,
            'member_count' => count($this->groups[$groupId]),
        ]);

        $this->logger->info('用户加入组', [
            'connection_id' => $connectionId,
            'group_id' => $groupId,
        ]);
    }

    /**
     * 处理离开组消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleLeaveGroup(string $connectionId, array $message): void
    {
        $groupId = $message['group_id'] ?? '';

        if (empty($groupId)) {
            $this->sendError($connectionId, 'MISSING_GROUP_ID', '缺少组ID');
            return;
        }

        // 从组中移除
        if (isset($this->groups[$groupId][$connectionId])) {
            unset($this->groups[$groupId][$connectionId]);
            
            // 清理空组
            if (empty($this->groups[$groupId])) {
                unset($this->groups[$groupId]);
            }
        }

        $this->sendSuccess($connectionId, 'leave_group', [
            'group_id' => $groupId,
        ]);

        $this->logger->info('用户离开组', [
            'connection_id' => $connectionId,
            'group_id' => $groupId,
        ]);
    }

    /**
     * 处理组消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleGroupMessage(string $connectionId, array $message): void
    {
        $groupId = $message['group_id'] ?? '';
        $content = $message['content'] ?? '';

        if (empty($groupId)) {
            $this->sendError($connectionId, 'MISSING_GROUP_ID', '缺少组ID');
            return;
        }

        // 检查用户是否在组中
        if (!isset($this->groups[$groupId][$connectionId])) {
            $this->sendError($connectionId, 'NOT_IN_GROUP', '您不在该组中');
            return;
        }

        // 获取发送者信息
        $connection = $this->connectionManager->getConnection($connectionId);
        $fromUserId = $connection['user_id'] ?? '';

        // 构建消息
        $messageData = [
            'type' => 'group_message',
            'group_id' => $groupId,
            'from_user_id' => $fromUserId,
            'content' => $content,
            'timestamp' => time(),
        ];

        $messageJson = json_encode($messageData);

        // 发送给组内成员
        $sentCount = 0;
        if (isset($this->groups[$groupId])) {
            foreach ($this->groups[$groupId] as $memberConnectionId => $true) {
                if ($memberConnectionId !== $connectionId) {
                    if ($this->connectionManager->sendText($memberConnectionId, $messageJson)) {
                        $sentCount++;
                    }
                }
            }
        }

        // Redis广播到其他实例
        $this->redisManager->publish('group', [
            'group_id' => $groupId,
            'exclude_connection_id' => $connectionId,
            'message' => $messageData,
        ]);

        $this->sendSuccess($connectionId, 'group_message', [
            'group_id' => $groupId,
            'recipients' => $sentCount,
        ]);
    }

    /**
     * 处理订阅消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleSubscribe(string $connectionId, array $message): void
    {
        $channels = $message['channels'] ?? [];

        if (empty($channels) || !is_array($channels)) {
            $this->sendError($connectionId, 'MISSING_CHANNELS', '缺少频道列表');
            return;
        }

        // 限制订阅频道数量
        $maxChannels = 10;
        if (count($channels) > $maxChannels) {
            $this->sendError($connectionId, 'TOO_MANY_CHANNELS', "最多订阅{$maxChannels}个频道");
            return;
        }

        // 订阅Redis频道
        foreach ($channels as $channel) {
            if ($this->validateChannelName($channel)) {
                $this->redisManager->subscribe($channel, function ($data) use ($connectionId) {
                    $this->connectionManager->sendText($connectionId, json_encode([
                        'type' => 'channel_message',
                        'channel' => $data['channel'] ?? '',
                        'data' => $data['data'] ?? null,
                    ]));
                });
            }
        }

        $this->sendSuccess($connectionId, 'subscribe', [
            'channels' => $channels,
        ]);
    }

    /**
     * 处理取消订阅消息
     * 
     * @param string $connectionId 连接ID
     * @param array $message 消息数组
     * @return void
     */
    private function handleUnsubscribe(string $connectionId, array $message): void
    {
        $channels = $message['channels'] ?? [];

        if (empty($channels) || !is_array($channels)) {
            $this->sendError($connectionId, 'MISSING_CHANNELS', '缺少频道列表');
            return;
        }

        // 取消订阅Redis频道
        foreach ($channels as $channel) {
            $this->redisManager->unsubscribe($channel);
        }

        $this->sendSuccess($connectionId, 'unsubscribe', [
            'channels' => $channels,
        ]);
    }

    /**
     * 处理Redis广播消息
     * 
     * @param array $data Redis消息数据
     * @return void
     */
    private function handleRedisBroadcast(array $data): void
    {
        $excludeConnectionId = $data['exclude_connection_id'] ?? '';
        $message = $data['message'] ?? [];

        $this->connectionManager->broadcast(
            json_encode($message),
            [$excludeConnectionId]
        );
    }

    /**
     * 处理Redis组消息
     * 
     * @param array $data Redis消息数据
     * @return void
     */
    private function handleRedisGroupMessage(array $data): void
    {
        $groupId = $data['group_id'] ?? '';
        $excludeConnectionId = $data['exclude_connection_id'] ?? '';
        $message = $data['message'] ?? [];

        if (!isset($this->groups[$groupId])) {
            return;
        }

        $messageJson = json_encode($message);

        foreach ($this->groups[$groupId] as $connectionId => $true) {
            if ($connectionId !== $excludeConnectionId) {
                $this->connectionManager->sendText($connectionId, $messageJson);
            }
        }
    }

    /**
     * 发送成功响应
     * 
     * @param string $connectionId 连接ID
     * @param string $type 响应类型
     * @param array $data 响应数据
     * @return void
     */
    private function sendSuccess(string $connectionId, string $type, array $data = []): void
    {
        $response = [
            'status' => 'success',
            'type' => $type,
            'data' => $data,
            'timestamp' => time(),
        ];

        $this->connectionManager->sendText($connectionId, json_encode($response));
    }

    /**
     * 发送错误响应
     * 
     * @param string $connectionId 连接ID
     * @param string $code 错误代码
     * @param string $message 错误消息
     * @return void
     */
    private function sendError(string $connectionId, string $code, string $message): void
    {
        $response = [
            'status' => 'error',
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
            'timestamp' => time(),
        ];

        $this->connectionManager->sendText($connectionId, json_encode($response));
    }

    /**
     * 验证组ID格式
     * 
     * @param string $groupId 组ID
     * @return bool 是否有效
     */
    private function validateGroupId(string $groupId): bool
    {
        // 只允许字母、数字、下划线和连字符
        return preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $groupId) === 1;
    }

    /**
     * 验证频道名称
     * 
     * @param string $channel 频道名称
     * @return bool 是否有效
     */
    private function validateChannelName(string $channel): bool
    {
        // 只允许字母、数字、下划线、连字符和冒号
        return preg_match('/^[a-zA-Z0-9_:-]{1,100}$/', $channel) === 1;
    }

    /**
     * 注册自定义消息处理器
     * 
     * @param string $type 消息类型
     * @param callable $handler 处理器回调
     * @return void
     */
    public function registerHandler(string $type, callable $handler): void
    {
        $this->handlers[$type] = $handler;
        $this->logger->info('注册消息处理器', ['type' => $type]);
    }

    /**
     * 获取组信息
     * 
     * @param string $groupId 组ID
     * @return array 组成员列表
     */
    public function getGroupInfo(string $groupId): array
    {
        return array_keys($this->groups[$groupId] ?? []);
    }

    /**
     * 获取所有组信息
     * 
     * @return array 所有组信息
     */
    public function getAllGroups(): array
    {
        $result = [];
        foreach ($this->groups as $groupId => $members) {
            $result[$groupId] = array_keys($members);
        }
        return $result;
    }
}
