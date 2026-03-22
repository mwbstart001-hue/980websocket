<?php

declare(strict_types=1);

namespace WebSocketServer\Security;

use Psr\Log\LoggerInterface;

/**
 * 安全管理器
 * 
 * 负责安全防护机制，包括连接限制、频率控制、IP黑名单、输入验证等
 * 防止DDoS攻击、暴力破解、恶意连接等安全威胁
 * 
 * @package WebSocketServer\Security
 */
class SecurityManager
{
    /**
     * @var LoggerInterface 日志记录器
     */
    private LoggerInterface $logger;

    /**
     * @var array IP连接计数器
     */
    private array $ipConnectionCounts = [];

    /**
     * @var array IP连接频率记录
     */
    private array $ipConnectionRates = [];

    /**
     * @var array 消息频率记录
     */
    private array $messageRates = [];

    /**
     * @var array IP黑名单
     */
    private array $blacklist = [];

    /**
     * @var array 可疑IP列表
     */
    private array $suspiciousIps = [];

    /**
     * @var int 连接频率限制（每分钟）
     */
    private int $maxConnectionsPerMinute;

    /**
     * @var int 消息速率限制（每秒）
     */
    private int $maxMessagesPerSecond;

    /**
     * @var int 消息突发限制
     */
    private int $messageBurstLimit;

    /**
     * 构造函数
     * 
     * @param LoggerInterface $logger 日志记录器
     */
    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->maxConnectionsPerMinute = (int)($_ENV['MAX_CONNECTIONS_PER_MINUTE'] ?? 100);
        $this->maxMessagesPerSecond = (int)($_ENV['MAX_MESSAGES_PER_SECOND'] ?? 10);
        $this->messageBurstLimit = (int)($_ENV['MESSAGE_BURST_LIMIT'] ?? 20);

        // 启动定时清理任务
        $this->startCleanupTask();
    }

    /**
     * 检查是否允许连接
     * 
     * @param string $clientInfo 客户端地址信息
     * @return bool 是否允许连接
     */
    public function allowConnection(string $clientInfo): bool
    {
        $ip = $this->extractIp($clientInfo);

        // 检查IP黑名单
        if ($this->isBlacklisted($ip)) {
            $this->logger->warning('拒绝黑名单IP连接', ['ip' => $ip]);
            return false;
        }

        // 检查连接频率
        if (!$this->checkConnectionRate($ip)) {
            $this->logger->warning('连接频率超限', ['ip' => $ip]);
            $this->markSuspicious($ip, 'connection_rate_limit');
            return false;
        }

        // 记录连接尝试
        $this->recordConnectionAttempt($ip);

        return true;
    }

    /**
     * 检查是否允许发送消息
     * 
     * @param string $connectionId 连接ID
     * @return bool 是否允许发送
     */
    public function allowMessage(string $connectionId): bool
    {
        $now = microtime(true);

        // 初始化消息频率记录
        if (!isset($this->messageRates[$connectionId])) {
            $this->messageRates[$connectionId] = [
                'count' => 0,
                'window_start' => $now,
                'burst_count' => 0,
            ];
        }

        $rate = &$this->messageRates[$connectionId];

        // 检查是否需要重置窗口
        if ($now - $rate['window_start'] >= 1.0) {
            $rate['count'] = 0;
            $rate['window_start'] = $now;
            $rate['burst_count'] = 0;
        }

        // 检查每秒消息数限制
        if ($rate['count'] >= $this->maxMessagesPerSecond) {
            $this->logger->warning('消息速率超限', [
                'connection_id' => $connectionId,
                'rate' => $rate['count'],
            ]);
            return false;
        }

        // 检查突发限制
        $rate['burst_count']++;
        if ($rate['burst_count'] > $this->messageBurstLimit) {
            $this->logger->warning('消息突发超限', [
                'connection_id' => $connectionId,
                'burst' => $rate['burst_count'],
            ]);
            return false;
        }

        $rate['count']++;
        return true;
    }

    /**
     * 验证输入数据
     * 
     * @param mixed $data 输入数据
     * @param string $type 数据类型
     * @return bool 验证是否通过
     */
    public function validateInput($data, string $type = 'string'): bool
    {
        switch ($type) {
            case 'string':
                return is_string($data) && $this->sanitizeString($data) === $data;
            
            case 'json':
                return $this->validateJson($data);
            
            case 'user_id':
                return $this->validateUserId($data);
            
            case 'group_id':
                return $this->validateGroupId($data);
            
            case 'message':
                return $this->validateMessageContent($data);
            
            default:
                return false;
        }
    }

    /**
     * 清理字符串（防止XSS）
     * 
     * @param string $input 输入字符串
     * @return string 清理后的字符串
     */
    public function sanitizeString(string $input): string
    {
        // 移除危险标签
        $dangerousTags = ['script', 'iframe', 'object', 'embed', 'form'];
        foreach ($dangerousTags as $tag) {
            $input = preg_replace("/<{$tag}[^>]*>.*?<\/{$tag}>/is", '', $input);
            $input = preg_replace("/<{$tag}[^>]*\/?>/is", '', $input);
        }

        // HTML实体编码
        $input = htmlspecialchars($input, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 移除控制字符
        $input = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $input);

        return $input;
    }

    /**
     * 添加IP到黑名单
     * 
     * @param string $ip IP地址
     * @param int $duration 黑名单持续时间（秒），0表示永久
     * @param string $reason 原因
     * @return void
     */
    public function addToBlacklist(string $ip, int $duration = 3600, string $reason = ''): void
    {
        $expireAt = $duration > 0 ? time() + $duration : 0;
        
        $this->blacklist[$ip] = [
            'added_at' => time(),
            'expire_at' => $expireAt,
            'reason' => $reason,
        ];

        $this->logger->warning('IP已加入黑名单', [
            'ip' => $ip,
            'duration' => $duration,
            'reason' => $reason,
        ]);
    }

    /**
     * 从黑名单移除IP
     * 
     * @param string $ip IP地址
     * @return void
     */
    public function removeFromBlacklist(string $ip): void
    {
        if (isset($this->blacklist[$ip])) {
            unset($this->blacklist[$ip]);
            $this->logger->info('IP已从黑名单移除', ['ip' => $ip]);
        }
    }

    /**
     * 检查IP是否在黑名单中
     * 
     * @param string $ip IP地址
     * @return bool 是否在黑名单中
     */
    public function isBlacklisted(string $ip): bool
    {
        if (!isset($this->blacklist[$ip])) {
            return false;
        }

        $entry = $this->blacklist[$ip];
        
        // 检查是否过期
        if ($entry['expire_at'] > 0 && $entry['expire_at'] < time()) {
            unset($this->blacklist[$ip]);
            return false;
        }

        return true;
    }

    /**
     * 标记可疑IP
     * 
     * @param string $ip IP地址
     * @param string $reason 原因
     * @return void
     */
    public function markSuspicious(string $ip, string $reason): void
    {
        if (!isset($this->suspiciousIps[$ip])) {
            $this->suspiciousIps[$ip] = [
                'count' => 0,
                'first_seen' => time(),
                'reasons' => [],
            ];
        }

        $this->suspiciousIps[$ip]['count']++;
        $this->suspiciousIps[$ip]['last_seen'] = time();
        $this->suspiciousIps[$ip]['reasons'][] = $reason;

        // 如果可疑次数过多，自动加入黑名单
        if ($this->suspiciousIps[$ip]['count'] >= 5) {
            $this->addToBlacklist($ip, 86400, '自动封禁：可疑行为次数过多');
        }
    }

    /**
     * 检查连接频率
     * 
     * @param string $ip IP地址
     * @return bool 是否允许连接
     */
    private function checkConnectionRate(string $ip): bool
    {
        $now = time();
        $windowStart = $now - 60; // 1分钟窗口

        if (!isset($this->ipConnectionRates[$ip])) {
            $this->ipConnectionRates[$ip] = [];
        }

        // 清理过期记录
        $this->ipConnectionRates[$ip] = array_filter(
            $this->ipConnectionRates[$ip],
            fn($timestamp) => $timestamp > $windowStart
        );

        // 检查频率
        return count($this->ipConnectionRates[$ip]) < $this->maxConnectionsPerMinute;
    }

    /**
     * 记录连接尝试
     * 
     * @param string $ip IP地址
     * @return void
     */
    private function recordConnectionAttempt(string $ip): void
    {
        if (!isset($this->ipConnectionRates[$ip])) {
            $this->ipConnectionRates[$ip] = [];
        }

        $this->ipConnectionRates[$ip][] = time();
    }

    /**
     * 验证JSON数据
     * 
     * @param mixed $data 数据
     * @return bool 是否有效
     */
    private function validateJson($data): bool
    {
        if (!is_string($data)) {
            return false;
        }

        json_decode($data);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * 验证用户ID
     * 
     * @param mixed $userId 用户ID
     * @return bool 是否有效
     */
    private function validateUserId($userId): bool
    {
        if (!is_string($userId)) {
            return false;
        }

        // 用户ID长度限制
        if (strlen($userId) < 1 || strlen($userId) > 64) {
            return false;
        }

        // 只允许字母、数字、下划线和连字符
        return preg_match('/^[a-zA-Z0-9_-]+$/', $userId) === 1;
    }

    /**
     * 验证组ID
     * 
     * @param mixed $groupId 组ID
     * @return bool 是否有效
     */
    private function validateGroupId($groupId): bool
    {
        if (!is_string($groupId)) {
            return false;
        }

        // 组ID长度限制
        if (strlen($groupId) < 1 || strlen($groupId) > 50) {
            return false;
        }

        // 只允许字母、数字、下划线和连字符
        return preg_match('/^[a-zA-Z0-9_-]+$/', $groupId) === 1;
    }

    /**
     * 验证消息内容
     * 
     * @param mixed $content 消息内容
     * @return bool 是否有效
     */
    private function validateMessageContent($content): bool
    {
        if (!is_string($content)) {
            return false;
        }

        // 消息长度限制
        $maxLength = (int)($_ENV['MAX_MESSAGE_SIZE'] ?? 1048576);
        if (strlen($content) > $maxLength) {
            return false;
        }

        // 检查是否包含危险内容
        $dangerousPatterns = [
            '<script',
            'javascript:',
            'onload=',
            'onerror=',
            'onclick=',
        ];

        $lowerContent = strtolower($content);
        foreach ($dangerousPatterns as $pattern) {
            if (str_contains($lowerContent, $pattern)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 提取IP地址
     * 
     * @param string $clientInfo 客户端地址信息
     * @return string IP地址
     */
    private function extractIp(string $clientInfo): string
    {
        $clientInfo = str_replace(['tcp://', 'tls://', 'udp://'], '', $clientInfo);
        
        if (str_contains($clientInfo, ':')) {
            $parts = explode(':', $clientInfo);
            return $parts[0];
        }

        return $clientInfo;
    }

    /**
     * 启动清理任务
     * 
     * @return void
     */
    private function startCleanupTask(): void
    {
        // 每5分钟清理一次过期数据
        \React\EventLoop\Loop::get()->addPeriodicTimer(300, function () {
            $this->cleanupExpiredData();
        });
    }

    /**
     * 清理过期数据
     * 
     * @return void
     */
    private function cleanupExpiredData(): void
    {
        $now = time();

        // 清理过期的黑名单条目
        foreach ($this->blacklist as $ip => $entry) {
            if ($entry['expire_at'] > 0 && $entry['expire_at'] < $now) {
                unset($this->blacklist[$ip]);
            }
        }

        // 清理过期的可疑IP记录
        $suspiciousTimeout = $now - 3600; // 1小时
        foreach ($this->suspiciousIps as $ip => $data) {
            if ($data['last_seen'] < $suspiciousTimeout) {
                unset($this->suspiciousIps[$ip]);
            }
        }

        // 清理过期的连接频率记录
        $rateTimeout = $now - 60;
        foreach ($this->ipConnectionRates as $ip => $timestamps) {
            $this->ipConnectionRates[$ip] = array_filter(
                $timestamps,
                fn($ts) => $ts > $rateTimeout
            );
            
            if (empty($this->ipConnectionRates[$ip])) {
                unset($this->ipConnectionRates[$ip]);
            }
        }

        $this->logger->debug('安全数据清理完成', [
            'blacklist_count' => count($this->blacklist),
            'suspicious_count' => count($this->suspiciousIps),
        ]);
    }

    /**
     * 获取安全统计信息
     * 
     * @return array 安全统计
     */
    public function getSecurityStats(): array
    {
        return [
            'blacklist_count' => count($this->blacklist),
            'suspicious_ips_count' => count($this->suspiciousIps),
            'monitored_ips_count' => count($this->ipConnectionRates),
            'message_rate_monitors' => count($this->messageRates),
        ];
    }

    /**
     * 获取黑名单列表
     * 
     * @return array 黑名单
     */
    public function getBlacklist(): array
    {
        return $this->blacklist;
    }

    /**
     * 获取可疑IP列表
     * 
     * @return array 可疑IP列表
     */
    public function getSuspiciousIps(): array
    {
        return $this->suspiciousIps;
    }
}
