<?php

declare(strict_types=1);

namespace WebSocketServer\Tests;

use PHPUnit\Framework\TestCase;
use WebSocketServer\Module\ConnectionManager;

class ConnectionManagerTest extends TestCase
{
    private ConnectionManager $manager;

    protected function setUp(): void
    {
        $this->manager = new ConnectionManager();
    }

    public function testAddConnection(): void
    {
        $this->manager->addConnection(1, '127.0.0.1', 12345);
        
        $this->assertTrue($this->manager->hasConnection(1));
        $this->assertEquals(1, $this->manager->getConnectionCount());
    }

    public function testRemoveConnection(): void
    {
        $this->manager->addConnection(1, '127.0.0.1', 12345);
        $this->manager->removeConnection(1);
        
        $this->assertFalse($this->manager->hasConnection(1));
        $this->assertEquals(0, $this->manager->getConnectionCount());
    }

    public function testSetConnectionAuth(): void
    {
        $this->manager->addConnection(1, '127.0.0.1', 12345);
        $this->manager->setConnectionAuth(1, ['user_id' => 100, 'username' => 'test']);
        
        $connection = $this->manager->getConnection(1);
        $this->assertEquals(100, $connection['user_id']);
        $this->assertEquals('test', $connection['user_data']['username']);
    }

    public function testGetConnectionsByIP(): void
    {
        $this->manager->addConnection(1, '127.0.0.1', 12345);
        $this->manager->addConnection(2, '127.0.0.1', 12346);
        $this->manager->addConnection(3, '192.168.1.1', 12347);
        
        $ipConnections = $this->manager->getConnectionsByIP('127.0.0.1');
        
        $this->assertCount(2, $ipConnections);
        $this->assertContains(1, $ipConnections);
        $this->assertContains(2, $ipConnections);
    }

    public function testJoinLeaveGroup(): void
    {
        $this->manager->addConnection(1, '127.0.0.1', 12345);
        $this->manager->addConnection(2, '127.0.0.1', 12346);
        
        $this->manager->joinGroup(1, 'chat');
        $this->manager->joinGroup(2, 'chat');
        
        $members = $this->manager->getGroupMembers('chat');
        $this->assertCount(2, $members);
        
        $this->manager->leaveGroup(1, 'chat');
        $members = $this->manager->getGroupMembers('chat');
        $this->assertCount(1, $members);
    }

    public function testGetStatistics(): void
    {
        $this->manager->addConnection(1, '127.0.0.1', 12345, true);
        $this->manager->addConnection(2, '127.0.0.1', 12346, false);
        $this->manager->setConnectionAuth(1, ['user_id' => 100]);
        
        $stats = $this->manager->getStatistics();
        
        $this->assertEquals(2, $stats['total_connections']);
        $this->assertEquals(1, $stats['ssl_connections']);
        $this->assertEquals(1, $stats['authenticated_connections']);
    }

    public function testConnectionMetadata(): void
    {
        $this->manager->addConnection(1, '127.0.0.1', 12345);
        $this->manager->setConnectionMetadata(1, 'device', 'mobile');
        
        $this->assertEquals('mobile', $this->manager->getConnectionMetadata(1, 'device'));
        $this->assertNull($this->manager->getConnectionMetadata(1, 'nonexistent'));
    }
}
