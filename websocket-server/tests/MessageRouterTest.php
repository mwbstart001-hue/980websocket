<?php

declare(strict_types=1);

namespace WebSocketServer\Tests;

use PHPUnit\Framework\TestCase;
use WebSocketServer\Message\MessageRouter;
use WebSocketServer\Connection\ConnectionManager;
use WebSocketServer\Auth\AuthManager;
use WebSocketServer\Redis\RedisManager;
use Psr\Log\LoggerInterface;

/**
 * 消息路由器测试类
 *
 * 测试消息路由模块的各项功能
 *
 * @package WebSocketServer\Tests
 */
class MessageRouterTest extends TestCase
{
    /**
     * @var MessageRouter 消息路由器实例
     */
    private MessageRouter $messageRouter;

    /**
     * @var ConnectionManager 模拟连接管理器
     */
    private $connectionManager;

    /**
     * @var AuthManager 模拟认证管理器
     */
    private $authManager;

    /**
     * @var RedisManager 模拟Redis管理器
     */
    private $redisManager;

    /**
     * @var LoggerInterface 模拟日志记录器
     */
    private $logger;

    /**
     * 测试前准备
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->connectionManager = $this->createMock(ConnectionManager::class);
        $this->authManager = $this->createMock(AuthManager::class);
        $this->redisManager = $this->createMock(RedisManager::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->messageRouter = new MessageRouter(
            $this->connectionManager,
            $this->authManager,
            $this->redisManager,
            $this->logger
        );
    }

    /**
     * 测试消息解析
     *
     * @return void
     */
    public function testParseMessage(): void
    {
        // 测试有效JSON
        $validJson = '{"type": "ping", "data": "test"}';
        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => true,
            'user_id' => 'user123'
        ]);
        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('pong')
            );

        $this->messageRouter->route('conn-123', $validJson);
    }

    /**
     * 测试无效JSON消息
     *
     * @return void
     */
    public function testInvalidJsonMessage(): void
    {
        $invalidJson = 'not valid json';

        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('INVALID_MESSAGE')
            );

        $this->messageRouter->route('conn-123', $invalidJson);
    }

    /**
     * 测试未认证访问受保护路由
     *
     * @return void
     */
    public function testUnauthorizedAccess(): void
    {
        $message = '{"type": "message", "target_user_id": "user456", "content": "hello"}';

        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => false,
            'user_id' => null
        ]);

        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('UNAUTHORIZED')
            );

        $this->messageRouter->route('conn-123', $message);
    }

    /**
     * 测试认证消息处理
     *
     * @return void
     */
    public function testAuthMessage(): void
    {
        $message = '{"type": "auth", "token": "valid-token"}';

        $this->authManager->method('validateToken')
            ->with('valid-token')
            ->willReturn([
                'valid' => true,
                'user_id' => 'user123',
                'expires_at' => time() + 300
            ]);

        $this->connectionManager->expects($this->once())
            ->method('setUserId')
            ->with('conn-123', 'user123');

        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('success')
            );

        $this->messageRouter->route('conn-123', $message);
    }

    /**
     * 测试无效Token认证
     *
     * @return void
     */
    public function testInvalidTokenAuth(): void
    {
        $message = '{"type": "auth", "token": "invalid-token"}';

        $this->authManager->method('validateToken')
            ->with('invalid-token')
            ->willReturn([
                'valid' => false,
                'error' => 'Token无效'
            ]);

        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('INVALID_TOKEN')
            );

        $this->messageRouter->route('conn-123', $message);
    }

    /**
     * 测试广播消息
     *
     * @return void
     */
    public function testBroadcastMessage(): void
    {
        $message = '{"type": "broadcast", "content": "Hello everyone!"}';

        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => true,
            'user_id' => 'user123'
        ]);

        $this->connectionManager->expects($this->once())
            ->method('broadcast')
            ->with(
                $this->stringContains('Hello everyone!'),
                $this->equalTo(['conn-123'])
            );

        $this->redisManager->expects($this->once())
            ->method('publish')
            ->with(
                $this->equalTo('broadcast'),
                $this->anything()
            );

        $this->messageRouter->route('conn-123', $message);
    }

    /**
     * 测试加入组
     *
     * @return void
     */
    public function testJoinGroup(): void
    {
        $message = '{"type": "join_group", "group_id": "room1"}';

        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => true,
            'user_id' => 'user123'
        ]);

        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('join_group')
            );

        $this->messageRouter->route('conn-123', $message);

        // 验证组信息
        $groupInfo = $this->messageRouter->getGroupInfo('room1');
        $this->assertContains('conn-123', $groupInfo);
    }

    /**
     * 测试离开组
     *
     * @return void
     */
    public function testLeaveGroup(): void
    {
        // 先加入组
        $joinMessage = '{"type": "join_group", "group_id": "room1"}';
        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => true,
            'user_id' => 'user123'
        ]);
        $this->messageRouter->route('conn-123', $joinMessage);

        // 再离开组
        $leaveMessage = '{"type": "leave_group", "group_id": "room1"}';
        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('leave_group')
            );

        $this->messageRouter->route('conn-123', $leaveMessage);

        // 验证已离开
        $groupInfo = $this->messageRouter->getGroupInfo('room1');
        $this->assertNotContains('conn-123', $groupInfo);
    }

    /**
     * 测试无效组ID
     *
     * @return void
     */
    public function testInvalidGroupId(): void
    {
        $message = '{"type": "join_group", "group_id": "invalid@group"}';

        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => true,
            'user_id' => 'user123'
        ]);

        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('INVALID_GROUP_ID')
            );

        $this->messageRouter->route('conn-123', $message);
    }

    /**
     * 测试未知消息类型
     *
     * @return void
     */
    public function testUnknownMessageType(): void
    {
        $message = '{"type": "unknown_type", "data": "test"}';

        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => true,
            'user_id' => 'user123'
        ]);

        $this->connectionManager->expects($this->once())
            ->method('sendText')
            ->with(
                $this->equalTo('conn-123'),
                $this->stringContains('UNKNOWN_TYPE')
            );

        $this->messageRouter->route('conn-123', $message);
    }

    /**
     * 测试自定义处理器注册
     *
     * @return void
     */
    public function testRegisterCustomHandler(): void
    {
        $customHandlerCalled = false;
        $this->messageRouter->registerHandler('custom', function ($connectionId, $message) use (&$customHandlerCalled) {
            $customHandlerCalled = true;
        });

        $message = '{"type": "custom", "data": "test"}';

        $this->connectionManager->method('getConnection')->willReturn([
            'authenticated' => true,
            'user_id' => 'user123'
        ]);

        $this->messageRouter->route('conn-123', $message);

        $this->assertTrue($customHandlerCalled);
    }
}
