<?php

namespace WebSocket\Server\Message;

use WebSocket\Server\Connection\Connection;
use WebSocket\Server\Connection\ConnectionManager;
use WebSocket\Server\Logger\Logger;

/**
 * MessageRouter - Handles message routing between connections
 * 消息路由器 - 处理连接之间的消息路由
 * 支持点对点、广播、组播、用户多设备消息
 */
class MessageRouter
{
    private ConnectionManager $connectionManager;

    public function __construct(ConnectionManager $connectionManager)
    {
        $this->connectionManager = $connectionManager;
    }

    /**
     * Route a message to its destination
     * 路由消息到目标
     * @param Message $message
     * @param Connection $sender
     * @return int 成功送达的连接数
     */
    public function route(Message $message, Connection $sender): int
    {
        $deliveredCount = 0;

        switch ($message->getTargetType()) {
            case Message::TARGET_SINGLE:
                $deliveredCount = $this->routeToSingle($message, $sender);
                break;

            case Message::TARGET_BROADCAST:
                $deliveredCount = $this->routeToBroadcast($message, $sender);
                break;

            case Message::TARGET_GROUP:
                $deliveredCount = $this->routeToGroup($message, $sender);
                break;

            case Message::TARGET_USER:
                $deliveredCount = $this->routeToUser($message, $sender);
                break;

            default:
                Logger::warning('Unknown message target type', [
                    'target_type' => $message->getTargetType(),
                    'message_id' => $message->getId()
                ]);
                break;
        }

        return $deliveredCount;
    }

    /**
     * Route to single connection
     * 点对点消息
     * @param Message $message
     * @param Connection $sender
     * @return int
     */
    private function routeToSingle(Message $message, Connection $sender): int
    {
        $targetId = $message->getTargetId();
        if (!$targetId) {
            Logger::warning('Single target message missing target_id', [
                'message_id' => $message->getId()
            ]);
            return 0;
        }

        $target = $this->connectionManager->getConnectionById($targetId);
        if (!$target || !$target->isConnected()) {
            Logger::debug('Target connection not found or disconnected', [
                'target_id' => $targetId,
                'message_id' => $message->getId()
            ]);
            return 0;
        }

        $this->sendMessage($message, $target, $sender);
        return 1;
    }

    /**
     * Route to all connections (broadcast)
     * 广播消息
     * @param Message $message
     * @param Connection $sender
     * @return int
     */
    private function routeToBroadcast(Message $message, Connection $sender): int
    {
        $deliveredCount = 0;
        $connections = $this->connectionManager->getAllConnections();

        foreach ($connections as $connection) {
            // 可选：是否排除发送者自己
            // if ($connection->getId() === $sender->getId()) {
            //     continue;
            // }

            if ($connection->isConnected()) {
                $this->sendMessage($message, $connection, $sender);
                $deliveredCount++;
            }
        }

        Logger::debug('Broadcast message sent', [
            'message_id' => $message->getId(),
            'delivered_count' => $deliveredCount,
            'sender_id' => $sender->getId()
        ]);

        return $deliveredCount;
    }

    /**
     * Route to group
     * 组播消息
     * @param Message $message
     * @param Connection $sender
     * @return int
     */
    private function routeToGroup(Message $message, Connection $sender): int
    {
        $groupId = $message->getTargetId();
        if (!$groupId) {
            Logger::warning('Group target message missing target_id', [
                'message_id' => $message->getId()
            ]);
            return 0;
        }

        $deliveredCount = 0;
        $connections = $this->connectionManager->getGroupConnections($groupId);

        foreach ($connections as $connection) {
            if ($connection->isConnected()) {
                $this->sendMessage($message, $connection, $sender);
                $deliveredCount++;
            }
        }

        Logger::debug('Group message sent', [
            'message_id' => $message->getId(),
            'group_id' => $groupId,
            'delivered_count' => $deliveredCount,
            'sender_id' => $sender->getId()
        ]);

        return $deliveredCount;
    }

    /**
     * Route to all connections of a user
     * 用户多设备消息 - 发送给该用户的所有连接
     * @param Message $message
     * @param Connection $sender
     * @return int
     */
    private function routeToUser(Message $message, Connection $sender): int
    {
        $userId = $message->getTargetId();
        if (!$userId) {
            Logger::warning('User target message missing target_id', [
                'message_id' => $message->getId()
            ]);
            return 0;
        }

        $deliveredCount = 0;
        $connections = $this->connectionManager->getConnectionsByUserId($userId);

        foreach ($connections as $connection) {
            if ($connection->isConnected()) {
                $this->sendMessage($message, $connection, $sender);
                $deliveredCount++;
            }
        }

        Logger::debug('User message sent', [
            'message_id' => $message->getId(),
            'user_id' => $userId,
            'delivered_count' => $deliveredCount,
            'sender_id' => $sender->getId()
        ]);

        return $deliveredCount;
    }

    /**
     * Send message to a single connection
     * 发送消息到单个连接
     * @param Message $message
     * @param Connection $target
     * @param Connection $sender
     */
    private function sendMessage(Message $message, Connection $target, Connection $sender): void
    {
        try {
            // 确保发送者ID已设置
            if (!$message->getSenderId()) {
                $message->setSenderId($sender->getUserId() ?? $sender->getId());
            }

            // 对消息进行签名
            $message->sign();

            // 转换为JSON并发送
            $json = $message->toJson();
            $target->send($json);

            Logger::logMessage(
                $target->getId(),
                $message->getType(),
                strlen($json),
                [
                    'message_id' => $message->getId(),
                    'sender_id' => $sender->getId(),
                    'target_type' => $message->getTargetType(),
                    'target_id' => $message->getTargetId()
                ]
            );
        } catch (\Exception $e) {
            Logger::logException($e, [
                'message_id' => $message->getId(),
                'target_id' => $target->getId(),
                'sender_id' => $sender->getId()
            ]);
        }
    }

    /**
     * Send a direct message to a connection
     * 直接发送消息到连接
     * @param Message $message
     * @param Connection $target
     */
    public function sendDirectMessage(Message $message, Connection $target): void
    {
        if ($target->isConnected()) {
            $message->sign();
            $target->send($message->toJson());
        }
    }

    /**
     * Send error message to a connection
     * 发送错误消息到连接
     * @param Connection $target
     * @param string $errorMessage
     * @param int $errorCode
     */
    public function sendError(Connection $target, string $errorMessage, int $errorCode = 400): void
    {
        if ($target->isConnected()) {
            $message = Message::create(
                Message::TYPE_ERROR,
                [
                    'code' => $errorCode,
                    'message' => $errorMessage
                ],
                Message::TARGET_SINGLE,
                $target->getId()
            );
            $message->sign();
            $target->send($message->toJson());
        }
    }

    /**
     * Send system message to a connection
     * 发送系统消息到连接
     * @param Connection $target
     * @param mixed $content
     */
    public function sendSystemMessage(Connection $target, mixed $content): void
    {
        if ($target->isConnected()) {
            $message = Message::create(
                Message::TYPE_SYSTEM,
                $content,
                Message::TARGET_SINGLE,
                $target->getId()
            );
            $message->sign();
            $target->send($message->toJson());
        }
    }

    /**
     * Send ACK message
     * 发送确认消息
     * @param Connection $target
     * @param string $originalMessageId
     */
    public function sendAck(Connection $target, string $originalMessageId): void
    {
        if ($target->isConnected()) {
            $message = Message::create(
                Message::TYPE_ACK,
                ['original_message_id' => $originalMessageId],
                Message::TARGET_SINGLE,
                $target->getId()
            );
            $message->sign();
            $target->send($message->toJson());
        }
    }
}
