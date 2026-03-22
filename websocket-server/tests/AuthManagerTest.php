<?php

declare(strict_types=1);

namespace WebSocketServer\Tests;

use PHPUnit\Framework\TestCase;
use WebSocketServer\Auth\AuthManager;
use Psr\Log\LoggerInterface;

/**
 * 认证管理器测试类
 *
 * 测试JWT认证模块的各项功能
 *
 * @package WebSocketServer\Tests
 */
class AuthManagerTest extends TestCase
{
    /**
     * @var AuthManager 认证管理器实例
     */
    private AuthManager $authManager;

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
        $this->authManager = new AuthManager($this->logger);
    }

    /**
     * 测试生成Token
     *
     * @return void
     */
    public function testGenerateToken(): void
    {
        $userId = 'user123';
        $result = $this->authManager->generateToken($userId);

        $this->assertArrayHasKey('token', $result);
        $this->assertArrayHasKey('expires_at', $result);
        $this->assertArrayHasKey('expires_in', $result);
        $this->assertNotEmpty($result['token']);
        $this->assertGreaterThan(time(), $result['expires_at']);
    }

    /**
     * 测试生成刷新Token
     *
     * @return void
     */
    public function testGenerateRefreshToken(): void
    {
        $userId = 'user123';
        $result = $this->authManager->generateRefreshToken($userId);

        $this->assertArrayHasKey('token', $result);
        $this->assertArrayHasKey('expires_at', $result);
        $this->assertNotEmpty($result['token']);
    }

    /**
     * 测试验证有效的Token
     *
     * @return void
     */
    public function testValidateValidToken(): void
    {
        $userId = 'user123';
        $tokenResult = $this->authManager->generateToken($userId);
        $token = $tokenResult['token'];

        $result = $this->authManager->validateToken($token);

        $this->assertTrue($result['valid']);
        $this->assertEquals($userId, $result['user_id']);
        $this->assertArrayHasKey('expires_at', $result);
    }

    /**
     * 测试验证无效的Token
     *
     * @return void
     */
    public function testValidateInvalidToken(): void
    {
        $result = $this->authManager->validateToken('invalid-token');

        $this->assertFalse($result['valid']);
        $this->assertArrayHasKey('error', $result);
    }

    /**
     * 测试验证过期的Token
     *
     * @return void
     */
    public function testValidateExpiredToken(): void
    {
        // 创建一个已过期Token（通过修改系统时间无法实现，这里仅测试结构）
        // 实际测试中可以使用一个已知的过期token
        $result = $this->authManager->validateToken('eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ1c2VyMTIzIiwiaWF0IjoxNzAwMDAwMDAwLCJleHAiOjE3MDAwMDAwMDAsInR5cGUiOiJhY2Nlc3MifQ.invalid');

        $this->assertFalse($result['valid']);
    }

    /**
     * 测试Token刷新
     *
     * @return void
     */
    public function testRefreshAccessToken(): void
    {
        $userId = 'user123';
        $refreshTokenResult = $this->authManager->generateRefreshToken($userId);
        $refreshToken = $refreshTokenResult['token'];

        $result = $this->authManager->refreshAccessToken($refreshToken);

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('access_token', $result);
        $this->assertArrayHasKey('refresh_token', $result);
    }

    /**
     * 测试使用无效的刷新Token
     *
     * @return void
     */
    public function testRefreshWithInvalidToken(): void
    {
        $result = $this->authManager->refreshAccessToken('invalid-refresh-token');

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('error', $result);
    }

    /**
     * 测试Token吊销
     *
     * @return void
     */
    public function testBlacklistToken(): void
    {
        $userId = 'user123';
        $tokenResult = $this->authManager->generateToken($userId);
        $token = $tokenResult['token'];

        // 验证Token有效
        $result = $this->authManager->validateToken($token);
        $this->assertTrue($result['valid']);

        // 吊销Token
        $this->authManager->blacklistToken($token);

        // 再次验证应该失败
        $result = $this->authManager->validateToken($token);
        $this->assertFalse($result['valid']);
        $this->assertEquals('Token已被吊销', $result['error']);
    }

    /**
     * 测试解析Token
     *
     * @return void
     */
    public function testDecodeToken(): void
    {
        $userId = 'user123';
        $tokenResult = $this->authManager->generateToken($userId);
        $token = $tokenResult['token'];

        $decoded = $this->authManager->decodeToken($token);

        $this->assertNotNull($decoded);
        $this->assertArrayHasKey('header', $decoded);
        $this->assertArrayHasKey('payload', $decoded);
        $this->assertEquals($userId, $decoded['payload']['sub']);
    }

    /**
     * 测试获取Token剩余时间
     *
     * @return void
     */
    public function testGetTokenRemainingTime(): void
    {
        $userId = 'user123';
        $tokenResult = $this->authManager->generateToken($userId);
        $token = $tokenResult['token'];

        $remainingTime = $this->authManager->getTokenRemainingTime($token);

        $this->assertGreaterThan(0, $remainingTime);
        // Token有效期5分钟
        $this->assertLessThanOrEqual(300, $remainingTime);
    }

    /**
     * 测试检查用户权限
     *
     * @return void
     */
    public function testCheckPermission(): void
    {
        // 普通用户权限
        $this->assertTrue($this->authManager->checkPermission('user123', 'read'));
        $this->assertTrue($this->authManager->checkPermission('user123', 'message:send'));

        // 管理员权限
        $this->assertTrue($this->authManager->checkPermission('admin', 'admin:access'));
    }

    /**
     * 测试获取用户角色
     *
     * @return void
     */
    public function testGetUserRoles(): void
    {
        $roles = $this->authManager->getUserRoles('user123');
        $this->assertContains('user', $roles);

        $adminRoles = $this->authManager->getUserRoles('admin');
        $this->assertContains('admin', $adminRoles);
    }

    /**
     * 测试设备指纹验证
     *
     * @return void
     */
    public function testValidateDeviceFingerprint(): void
    {
        $validFingerprint = str_repeat('a', 32);
        $this->assertTrue($this->authManager->validateDeviceFingerprint('user123', $validFingerprint));

        $invalidFingerprint = 'short';
        $this->assertFalse($this->authManager->validateDeviceFingerprint('user123', $invalidFingerprint));
    }
}
