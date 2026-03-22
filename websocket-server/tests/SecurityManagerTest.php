<?php

declare(strict_types=1);

namespace WebSocketServer\Tests;

use PHPUnit\Framework\TestCase;
use WebSocketServer\Security\SecurityManager;
use Psr\Log\LoggerInterface;

/**
 * 安全管理器测试类
 *
 * 测试安全防护模块的各项功能
 *
 * @package WebSocketServer\Tests
 */
class SecurityManagerTest extends TestCase
{
    /**
     * @var SecurityManager 安全管理器实例
     */
    private SecurityManager $securityManager;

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
        $this->securityManager = new SecurityManager($this->logger);
    }

    /**
     * 测试允许正常连接
     *
     * @return void
     */
    public function testAllowNormalConnection(): void
    {
        $clientInfo = '192.168.1.1:12345';
        $this->assertTrue($this->securityManager->allowConnection($clientInfo));
    }

    /**
     * 测试黑名单IP连接被拒绝
     *
     * @return void
     */
    public function testBlacklistIpConnectionDenied(): void
    {
        $ip = '192.168.1.100';
        $clientInfo = $ip . ':12345';

        // 添加到黑名单
        $this->securityManager->addToBlacklist($ip, 3600, '测试');

        $this->assertFalse($this->securityManager->allowConnection($clientInfo));
    }

    /**
     * 测试从黑名单移除IP
     *
     * @return void
     */
    public function testRemoveFromBlacklist(): void
    {
        $ip = '192.168.1.100';
        $clientInfo = $ip . ':12345';

        // 添加到黑名单
        $this->securityManager->addToBlacklist($ip, 3600, '测试');
        $this->assertFalse($this->securityManager->allowConnection($clientInfo));

        // 从黑名单移除
        $this->securityManager->removeFromBlacklist($ip);
        $this->assertTrue($this->securityManager->allowConnection($clientInfo));
    }

    /**
     * 测试检查IP是否在黑名单中
     *
     * @return void
     */
    public function testIsBlacklisted(): void
    {
        $ip = '192.168.1.100';

        $this->assertFalse($this->securityManager->isBlacklisted($ip));

        $this->securityManager->addToBlacklist($ip, 3600, '测试');
        $this->assertTrue($this->securityManager->isBlacklisted($ip));
    }

    /**
     * 测试消息频率限制
     *
     * @return void
     */
    public function testMessageRateLimit(): void
    {
        $connectionId = 'conn-123';

        // 前10条消息应该被允许
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue(
                $this->securityManager->allowMessage($connectionId),
                "第" . ($i + 1) . "条消息应该被允许"
            );
        }

        // 第11条消息应该被拒绝
        $this->assertFalse($this->securityManager->allowMessage($connectionId));
    }

    /**
     * 测试输入验证 - 字符串
     *
     * @return void
     */
    public function testValidateInputString(): void
    {
        $this->assertTrue($this->securityManager->validateInput('hello world', 'string'));
        $this->assertFalse($this->securityManager->validateInput(123, 'string'));
    }

    /**
     * 测试输入验证 - JSON
     *
     * @return void
     */
    public function testValidateInputJson(): void
    {
        $this->assertTrue($this->securityManager->validateInput('{"key": "value"}', 'json'));
        $this->assertFalse($this->securityManager->validateInput('invalid json', 'json'));
        $this->assertFalse($this->securityManager->validateInput(['not', 'a', 'string'], 'json'));
    }

    /**
     * 测试输入验证 - 用户ID
     *
     * @return void
     */
    public function testValidateInputUserId(): void
    {
        $this->assertTrue($this->securityManager->validateInput('user123', 'user_id'));
        $this->assertTrue($this->securityManager->validateInput('user_123', 'user_id'));
        $this->assertTrue($this->securityManager->validateInput('user-123', 'user_id'));
        $this->assertFalse($this->securityManager->validateInput('', 'user_id'));
        $this->assertFalse($this->securityManager->validateInput('user@123', 'user_id'));
        $this->assertFalse($this->securityManager->validateInput(str_repeat('a', 65), 'user_id'));
    }

    /**
     * 测试输入验证 - 组ID
     *
     * @return void
     */
    public function testValidateInputGroupId(): void
    {
        $this->assertTrue($this->securityManager->validateInput('group123', 'group_id'));
        $this->assertFalse($this->securityManager->validateInput('', 'group_id'));
        $this->assertFalse($this->securityManager->validateInput('group@123', 'group_id'));
    }

    /**
     * 测试输入验证 - 消息内容
     *
     * @return void
     */
    public function testValidateInputMessage(): void
    {
        $this->assertTrue($this->securityManager->validateInput('Hello World', 'message'));
        $this->assertFalse($this->securityManager->validateInput('<script>alert(1)</script>', 'message'));
        $this->assertFalse($this->securityManager->validateInput('javascript:alert(1)', 'message'));
    }

    /**
     * 测试字符串清理
     *
     * @return void
     */
    public function testSanitizeString(): void
    {
        // 测试HTML标签转义
        $input = '<script>alert(1)</script>';
        $sanitized = $this->securityManager->sanitizeString($input);
        $this->assertStringNotContainsString('<script>', $sanitized);
        $this->assertStringContainsString('&lt;', $sanitized);

        // 测试危险标签移除
        $input = '<iframe src="http://evil.com"></iframe>';
        $sanitized = $this->securityManager->sanitizeString($input);
        $this->assertStringNotContainsString('<iframe', $sanitized);
    }

    /**
     * 测试可疑IP标记
     *
     * @return void
     */
    public function testMarkSuspicious(): void
    {
        $ip = '192.168.1.200';

        // 标记为可疑
        $this->securityManager->markSuspicious($ip, 'test_reason');

        $suspiciousIps = $this->securityManager->getSuspiciousIps();
        $this->assertArrayHasKey($ip, $suspiciousIps);
        $this->assertEquals(1, $suspiciousIps[$ip]['count']);
    }

    /**
     * 测试获取安全统计
     *
     * @return void
     */
    public function testGetSecurityStats(): void
    {
        $stats = $this->securityManager->getSecurityStats();

        $this->assertArrayHasKey('blacklist_count', $stats);
        $this->assertArrayHasKey('suspicious_ips_count', $stats);
        $this->assertArrayHasKey('monitored_ips_count', $stats);
        $this->assertArrayHasKey('message_rate_monitors', $stats);
    }

    /**
     * 测试获取黑名单列表
     *
     * @return void
     */
    public function testGetBlacklist(): void
    {
        $ip = '192.168.1.100';
        $this->securityManager->addToBlacklist($ip, 3600, '测试');

        $blacklist = $this->securityManager->getBlacklist();
        $this->assertArrayHasKey($ip, $blacklist);
        $this->assertArrayHasKey('added_at', $blacklist[$ip]);
        $this->assertArrayHasKey('expire_at', $blacklist[$ip]);
        $this->assertArrayHasKey('reason', $blacklist[$ip]);
    }
}
