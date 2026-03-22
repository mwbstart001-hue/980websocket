<?php

declare(strict_types=1);

namespace WebSocketServer\Tests;

use PHPUnit\Framework\TestCase;
use WebSocketServer\Connection\ConnectionManager;
use Psr\Log\LoggerInterface;

/**
 * 连接管理器测试类
 *
 * 测试连接管理模块的各项功能
 *
 * @package WebSocketServer\Tests
 */
class ConnectionManagerTest extends TestCase
{
    /**
     * @var ConnectionManager 连接管理器实例
     */
    private ConnectionManager $connectionManager;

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
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->connectionManager = new ConnectionManager(
            100,  // 最大连接数
            10,   // 每IP最大连接数
            $this->logger
        );
    }

    /**
     * 测试连接数限制
     *
     * @return void
     */
    public function testConnectionLimit(): void
    {
        // 测试IP连接数限制
        $clientInfo = '192.168.1.1:12345';

        // 模拟达到IP连接数限制
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue(
                $this->connectionManager->canAcceptConnection($clientInfo),
                "第" . ($i + 1) . "个连接应该被接受"
            );
        }

        // 第11个连接应该被拒绝
        $this->assertFalse(
            $this->connectionManager->canAcceptConnection($clientInfo),
            "第11个连接应该被拒绝"
        );
    }

    /**
     * 测试不同IP的连接限制
     *
     * @return void
     */
    public function testDifferentIpConnectionLimit(): void
    {
        $ip1 = '192.168.1.1:12345';
        $ip2 = '192.168.1.2:12345';

        // 第一个IP达到限制
        for ($i = 0; $i < 10; $i++) {
            $this->connectionManager->canAcceptConnection($ip1);
        }

        $this->assertFalse($this->connectionManager->canAcceptConnection($ip1));

        // 第二个IP应该仍然可以连接
        $this->assertTrue($this->connectionManager->canAcceptConnection($ip2));
    }

    /**
     * 测试连接注册
     *
     * @return void
     */
    public function testRegisterConnection(): void
    {
        $mockConnection = $this->createMock(\React\Socket\ConnectionInterface::class);
        $mockConnection->method('getRemoteAddress')->willReturn('192.168.1.1:12345');

        $connectionId = $this->connectionManager->registerConnection($mockConnection);

        $this->assertNotEmpty($connectionId);
        $this->assertStringStartsWith('ws', $connectionId);
    }

    /**
     * 测试获取连接信息
     *
     * @return void
     */
    public function testGetConnection(): void
    {
        $mockConnection = $this->createMock(\React\Socket\ConnectionInterface::class);
        $mockConnection->method('getRemoteAddress')->willReturn('192.168.1.1:12345');

        $connectionId = $this->connectionManager->registerConnection($mockConnection);
        $connection = $this->connectionManager->getConnection($connectionId);

        $this->assertNotNull($connection);
        $this->assertEquals('192.168.1.1', $connection['ip']);
        $this->assertFalse($connection['authenticated']);
    }

    /**
     * 测试获取不存在的连接
     *
     * @return void
     */
    public function testGetNonExistentConnection(): void
    {
        $connection = $this->connectionManager->getConnection('non-existent-id');
        $this->assertNull($connection);
    }

    /**
     * 测试连接数统计
     *
     * @return void
     */
    public function testGetConnectionCount(): void
    {
        $this->assertEquals(0, $this->connectionManager->getConnectionCount());

        $mockConnection = $this->createMock(\React\Socket\ConnectionInterface::class);
        $mockConnection->method('getRemoteAddress')->willReturn('192.168.1.1:12345');

        $this->connectionManager->registerConnection($mockConnection);
        $this->assertEquals(1, $this->connectionManager->getConnectionCount());
    }

    /**
     * 测试设置用户ID
     *
     * @return void
     */
    public function testSetUserId(): void
    {
        $mockConnection = $this->createMock(\React\Socket\ConnectionInterface::class);
        $mockConnection->method('getRemoteAddress')->willReturn('192.168.1.1:12345');

        $connectionId = $this->connectionManager->registerConnection($mockConnection);
        $this->connectionManager->setUserId($connectionId, 'user123');

        $connection = $this->connectionManager->getConnection($connectionId);
        $this->assertEquals('user123', $connection['user_id']);
        $this->assertTrue($connection['authenticated']);
    }

    /**
     * 测试获取用户的所有连接
     *
     * @return void
     */
    public function testGetConnectionsByUser(): void
    {
        $mockConnection1 = $this->createMock(\React\Socket\ConnectionInterface::class);
        $mockConnection1->method('getRemoteAddress')->willReturn('192.168.1.1:12345');

        $mockConnection2 = $this->createMock(\React\Socket\ConnectionInterface::class);
        $mockConnection2->method('getRemoteAddress')->willReturn('192.168.1.2:12345');

        $connectionId1 = $this->connectionManager->registerConnection($mockConnection1);
        $connectionId2 = $this->connectionManager->registerConnection($mockConnection2);

        $this->connectionManager->setUserId($connectionId1, 'user123');
        $this->connectionManager->setUserId($connectionId2, 'user123');

        $connections = $this->connectionManager->getConnectionsByUser('user123');
        $this->assertCount(2, $connections);
        $this->assertContains($connectionId1, $connections);
        $this->assertContains($connectionId2, $connections);
    }

    /**
     * 测试握手状态
     *
     * @return void
     */
    public function testHandshakeStatus(): void
    {
        $mockConnection = $this->createMock(\React\Socket\ConnectionInterface::class);
        $mockConnection->method('getRemoteAddress')->willReturn('192.168.1.1:12345');

        $connectionId = $this->connectionManager->registerConnection($mockConnection);

        $this->assertFalse($this->connectionManager->isHandshakeComplete($connectionId));

        $this->connectionManager->completeHandshake($connectionId, ['upgrade' => 'websocket']);

        $this->assertTrue($this->connectionManager->isHandshakeComplete($connectionId));
    }
}
