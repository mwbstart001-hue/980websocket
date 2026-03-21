<?php

namespace App\Modules;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Exception;

/**
 * 认证模块
 * 处理 JWT Token 的生成与校验
 */
class AuthProvider
{
    private $config;

    public function __construct()
    {
        $this->config = require __DIR__ . '/../../config/auth.php';
    }

    /**
     * 验证 Token 并检查 IP 绑定
     * @param string $token
     * @param string $currentIp 用于双重认证验证的当前连接 IP
     * @return array|null 成功返回负载，失败返回 null
     */
    public function verify(string $token, string $currentIp): ?array
    {
        try {
            $decoded = JWT::decode($token, new Key($this->config['secret_key'], $this->config['algorithm']));
            $decodedArray = (array)$decoded;
            
            // 双重认证：检查 IP 绑定（如果 payload 中包含 ip 字段）
            if (isset($decodedArray['ip']) && $decodedArray['ip'] !== $currentIp) {
                Logger::getInstance()->warning("Token IP 绑定检查失败: 期望 {$decodedArray['ip']}, 实际 {$currentIp}");
                return null;
            }

            return $decodedArray;
        } catch (Exception $e) {
            Logger::getInstance()->warning("Token 验证失败: " . $e->getMessage());
            return null;
        }
    }

    /**
     * 生成 Token
     * @param int $userId 用户 ID
     * @param string $role 角色 (admin/user)
     * @param string|null $bindIp 绑定的 IP 地址 (双重认证)
     * @return string
     */
    public function generate(int $userId, string $role = 'user', string $bindIp = null): string
    {
        $payload = [
            'iss'  => 'ws-server',
            'sub'  => $userId,
            'role' => $role, // RBAC 支持
            'iat'  => time(),
            'exp'  => time() + $this->config['token_ttl']
        ];
        
        if ($bindIp) {
            $payload['ip'] = $bindIp; // 存储绑定 IP
        }

        return JWT::encode($payload, $this->config['secret_key'], $this->config['algorithm']);
    }
}
