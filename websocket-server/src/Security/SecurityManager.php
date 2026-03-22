<?php

declare(strict_types=1);

namespace WebSocketServer\Security;

use WebSocketServer\Config;
use WebSocketServer\Exception\{AuthenticationException, ConnectionException, MessageException};

class SecurityManager
{
    private Config $config;
    private JwtAuth $jwtAuth;
    private array $ipConnections = [];
    private array $messageRates = [];
    private array $ipWhitelist;
    private array $ipBlacklist;
    private int $maxConnectionsPerIP;
    private int $maxMessageRate;
    private int $messageRateWindow;
    private int $maxMessageSize;
    private array $blockedIPs = [];
    private array $suspiciousActivities = [];

    public function __construct(JwtAuth $jwtAuth)
    {
        $this->config = Config::getInstance();
        $this->jwtAuth = $jwtAuth;

        $securityConfig = $this->config->getSecurityConfig();
        $this->ipWhitelist = $securityConfig['ip_whitelist'];
        $this->ipBlacklist = $securityConfig['ip_blacklist'];
        $this->maxConnectionsPerIP = $securityConfig['max_connections_per_ip'];
        $this->maxMessageRate = $securityConfig['max_message_rate'];
        $this->messageRateWindow = $securityConfig['message_rate_window'];
        $this->maxMessageSize = $securityConfig['max_message_size'];
    }

    public function checkConnection(string $ip): array
    {
        if (in_array($ip, $this->ipBlacklist) || isset($this->blockedIPs[$ip])) {
            return [
                'allowed' => false,
                'reason' => 'IP is blocked',
            ];
        }

        if (!empty($this->ipWhitelist) && !in_array($ip, $this->ipWhitelist)) {
            return [
                'allowed' => false,
                'reason' => 'IP is not in whitelist',
            ];
        }

        if (!isset($this->ipConnections[$ip])) {
            $this->ipConnections[$ip] = 0;
        }

        if ($this->ipConnections[$ip] >= $this->maxConnectionsPerIP) {
            $this->recordSuspiciousActivity($ip, 'connection_limit_exceeded');
            return [
                'allowed' => false,
                'reason' => "Maximum connections per IP exceeded ({$this->maxConnectionsPerIP})",
            ];
        }

        $this->ipConnections[$ip]++;

        return [
            'allowed' => true,
            'reason' => '',
        ];
    }

    public function releaseConnection(string $ip): void
    {
        if (isset($this->ipConnections[$ip]) && $this->ipConnections[$ip] > 0) {
            $this->ipConnections[$ip]--;
        }
    }

    public function authenticate(array $queryParams, array $headers): array
    {
        $token = $queryParams['token'] ?? null;

        if (!$token) {
            $authHeader = $headers['authorization'] ?? $headers['Authorization'] ?? '';
            $token = $this->jwtAuth->extractTokenFromHeader($authHeader);
        }

        if (!$token) {
            return [
                'authenticated' => false,
                'message' => 'Authentication token is required',
            ];
        }

        try {
            $result = $this->jwtAuth->validateToken($token);
            return [
                'authenticated' => true,
                'user' => $result['user'],
            ];
        } catch (AuthenticationException $e) {
            return [
                'authenticated' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function checkMessageRate(int $fd): array
    {
        $now = time();
        $windowStart = $now - $this->messageRateWindow;

        if (!isset($this->messageRates[$fd])) {
            $this->messageRates[$fd] = [];
        }

        $this->messageRates[$fd] = array_filter(
            $this->messageRates[$fd],
            fn($timestamp) => $timestamp > $windowStart
        );

        $messageCount = count($this->messageRates[$fd]);

        if ($messageCount >= $this->maxMessageRate) {
            return [
                'allowed' => false,
                'message' => "Rate limit exceeded: {$this->maxMessageRate} messages per {$this->messageRateWindow} second(s)",
            ];
        }

        $this->messageRates[$fd][] = $now;

        return [
            'allowed' => true,
            'message' => '',
        ];
    }

    public function checkMessageSize(int $size): bool
    {
        return $size <= $this->maxMessageSize;
    }

    public function validateInput(string $input): string
    {
        $input = trim($input);
        $input = stripslashes($input);
        $input = htmlspecialchars($input, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        
        return $input;
    }

    public function sanitizeArray(array $data): array
    {
        $sanitized = [];
        
        foreach ($data as $key => $value) {
            $key = $this->validateInput((string)$key);
            
            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeArray($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->validateInput($value);
            } else {
                $sanitized[$key] = $value;
            }
        }
        
        return $sanitized;
    }

    public function blockIP(string $ip, int $duration = 3600): void
    {
        $this->blockedIPs[$ip] = time() + $duration;
    }

    public function unblockIP(string $ip): void
    {
        unset($this->blockedIPs[$ip]);
    }

    public function isIPBlocked(string $ip): bool
    {
        if (!isset($this->blockedIPs[$ip])) {
            return false;
        }

        if ($this->blockedIPs[$ip] < time()) {
            unset($this->blockedIPs[$ip]);
            return false;
        }

        return true;
    }

    public function addToBlacklist(string $ip): void
    {
        if (!in_array($ip, $this->ipBlacklist)) {
            $this->ipBlacklist[] = $ip;
        }
    }

    public function removeFromBlacklist(string $ip): void
    {
        $key = array_search($ip, $this->ipBlacklist);
        if ($key !== false) {
            unset($this->ipBlacklist[$key]);
            $this->ipBlacklist = array_values($this->ipBlacklist);
        }
    }

    public function addToWhitelist(string $ip): void
    {
        if (!in_array($ip, $this->ipWhitelist)) {
            $this->ipWhitelist[] = $ip;
        }
    }

    public function removeFromWhitelist(string $ip): void
    {
        $key = array_search($ip, $this->ipWhitelist);
        if ($key !== false) {
            unset($this->ipWhitelist[$key]);
            $this->ipWhitelist = array_values($this->ipWhitelist);
        }
    }

    private function recordSuspiciousActivity(string $ip, string $type): void
    {
        if (!isset($this->suspiciousActivities[$ip])) {
            $this->suspiciousActivities[$ip] = [];
        }

        $this->suspiciousActivities[$ip][] = [
            'type' => $type,
            'timestamp' => time(),
        ];

        $recentActivities = array_filter(
            $this->suspiciousActivities[$ip],
            fn($activity) => $activity['timestamp'] > time() - 3600
        );

        if (count($recentActivities) >= 5) {
            $this->blockIP($ip, 86400);
        }
    }

    public function cleanupRateLimiters(): void
    {
        $now = time();
        $windowStart = $now - $this->messageRateWindow;

        foreach ($this->messageRates as $fd => $timestamps) {
            $this->messageRates[$fd] = array_filter(
                $timestamps,
                fn($timestamp) => $timestamp > $windowStart
            );

            if (empty($this->messageRates[$fd])) {
                unset($this->messageRates[$fd]);
            }
        }
    }

    public function cleanupBlockedIPs(): int
    {
        $now = time();
        $cleaned = 0;

        foreach ($this->blockedIPs as $ip => $expiry) {
            if ($expiry < $now) {
                unset($this->blockedIPs[$ip]);
                $cleaned++;
            }
        }

        return $cleaned;
    }

    public function getSecurityStats(): array
    {
        return [
            'total_ip_connections' => count($this->ipConnections),
            'blocked_ips' => count($this->blockedIPs),
            'blacklist_count' => count($this->ipBlacklist),
            'whitelist_count' => count($this->ipWhitelist),
            'suspicious_ips' => count($this->suspiciousActivities),
            'rate_limited_fds' => count($this->messageRates),
        ];
    }

    public function getJwtAuth(): JwtAuth
    {
        return $this->jwtAuth;
    }

    public function verifyMessageIntegrity(string $message, string $signature, string $secret): bool
    {
        $expectedSignature = hash_hmac('sha256', $message, $secret);
        return hash_equals($expectedSignature, $signature);
    }

    public function signMessage(string $message, string $secret): string
    {
        return hash_hmac('sha256', $message, $secret);
    }
}
