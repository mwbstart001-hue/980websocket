<?php

declare(strict_types=1);

namespace WebSocketServer\Tests;

use PHPUnit\Framework\TestCase;
use WebSocketServer\Security\JwtAuth;
use WebSocketServer\Exception\AuthenticationException;

class JwtAuthTest extends TestCase
{
    private JwtAuth $jwtAuth;
    private string $testSecret = 'test-secret-key-for-unit-testing';

    protected function setUp(): void
    {
        $this->jwtAuth = new JwtAuth();
        $reflection = new \ReflectionClass($this->jwtAuth);
        $property = $reflection->getProperty('secret');
        $property->setAccessible(true);
        $property->setValue($this->jwtAuth, $this->testSecret);
    }

    public function testGenerateToken(): void
    {
        $userData = [
            'user_id' => 1,
            'username' => 'testuser',
            'roles' => ['user'],
        ];

        $token = $this->jwtAuth->generateToken($userData);
        
        $this->assertNotEmpty($token);
        $this->assertIsString($token);
    }

    public function testGenerateTokenPair(): void
    {
        $userData = ['user_id' => 1, 'username' => 'testuser'];
        $pair = $this->jwtAuth->generateTokenPair($userData);
        
        $this->assertArrayHasKey('access_token', $pair);
        $this->assertArrayHasKey('refresh_token', $pair);
        $this->assertArrayHasKey('expires_in', $pair);
        $this->assertArrayHasKey('token_type', $pair);
        $this->assertEquals('Bearer', $pair['token_type']);
    }

    public function testValidateToken(): void
    {
        $userData = [
            'user_id' => 1,
            'username' => 'testuser',
            'roles' => ['user'],
            'permissions' => ['read', 'write'],
        ];

        $token = $this->jwtAuth->generateToken($userData);
        $result = $this->jwtAuth->validateToken($token);
        
        $this->assertTrue($result['valid']);
        $this->assertEquals(1, $result['user']['user_id']);
        $this->assertEquals('testuser', $result['user']['username']);
    }

    public function testInvalidToken(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->jwtAuth->validateToken('invalid.token.here');
    }

    public function testBlacklistToken(): void
    {
        $userData = ['user_id' => 1];
        $token = $this->jwtAuth->generateToken($userData);
        
        $result = $this->jwtAuth->validateToken($token);
        $this->assertTrue($result['valid']);
        
        $this->jwtAuth->blacklist($token);
        
        $this->assertTrue($this->jwtAuth->isBlacklisted($token));
        
        $this->expectException(AuthenticationException::class);
        $this->jwtAuth->validateToken($token);
    }

    public function testExtractTokenFromHeader(): void
    {
        $header = 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.test';
        $token = $this->jwtAuth->extractTokenFromHeader($header);
        
        $this->assertEquals('eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.test', $token);
    }

    public function testHasPermission(): void
    {
        $user = ['permissions' => ['read', 'write']];
        
        $this->assertTrue($this->jwtAuth->hasPermission($user, 'read'));
        $this->assertTrue($this->jwtAuth->hasPermission($user, 'write'));
        $this->assertFalse($this->jwtAuth->hasPermission($user, 'delete'));
    }

    public function testHasRole(): void
    {
        $user = ['roles' => ['user', 'moderator']];
        
        $this->assertTrue($this->jwtAuth->hasRole($user, 'user'));
        $this->assertTrue($this->jwtAuth->hasRole($user, 'moderator'));
        $this->assertFalse($this->jwtAuth->hasRole($user, 'admin'));
    }

    public function testCheckResourceAccess(): void
    {
        $user = ['permissions' => ['messages.read', 'messages.write', 'users.*']];
        
        $this->assertTrue($this->jwtAuth->checkResourceAccess($user, 'messages', 'read'));
        $this->assertTrue($this->jwtAuth->checkResourceAccess($user, 'messages', 'write'));
        $this->assertFalse($this->jwtAuth->checkResourceAccess($user, 'messages', 'delete'));
        $this->assertTrue($this->jwtAuth->checkResourceAccess($user, 'users', 'read'));
        $this->assertTrue($this->jwtAuth->checkResourceAccess($user, 'users', 'delete'));
    }
}
