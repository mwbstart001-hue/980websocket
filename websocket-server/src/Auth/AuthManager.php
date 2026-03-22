<?php

declare(strict_types=1);

namespace WebSocketServer\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Psr\Log\LoggerInterface;

/**
 * 认证管理器
 * 
 * 负责JWT Token的生成、验证和刷新
 * 支持Token过期检查、权限验证等功能
 * 
 * @package WebSocketServer\Auth
 */
class AuthManager
{
    /**
     * @var string JWT密钥
     */
    private string $secretKey;

    /**
     * @var string JWT算法
     */
    private string $algorithm;

    /**
     * @var int Token过期时间（分钟）
     */
    private int $tokenExpireMinutes;

    /**
     * @var int 刷新Token过期时间（天）
     */
    private int $refreshTokenExpireDays;

    /**
     * @var LoggerInterface 日志记录器
     */
    private LoggerInterface $logger;

    /**
     * @var array 黑名单Token列表
     */
    private array $blacklist = [];

    /**
     * @var array 用户权限缓存
     */
    private array $permissionsCache = [];

    /**
     * 构造函数
     * 
     * @param LoggerInterface $logger 日志记录器
     */
    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->secretKey = $_ENV['JWT_SECRET_KEY'] ?? 'default-secret-key-change-in-production';
        $this->algorithm = $_ENV['JWT_ALGORITHM'] ?? 'HS256';
        $this->tokenExpireMinutes = (int)($_ENV['JWT_EXPIRE_MINUTES'] ?? 5);
        $this->refreshTokenExpireDays = (int)($_ENV['JWT_REFRESH_EXPIRE_DAYS'] ?? 7);
    }

    /**
     * 生成访问Token
     * 
     * @param string $userId 用户ID
     * @param array $payload 额外载荷数据
     * @return array Token信息
     */
    public function generateToken(string $userId, array $payload = []): array
    {
        $issuedAt = time();
        $expirationTime = $issuedAt + ($this->tokenExpireMinutes * 60);

        $tokenPayload = array_merge([
            'iat' => $issuedAt,
            'exp' => $expirationTime,
            'sub' => $userId,
            'type' => 'access',
            'jti' => $this->generateTokenId(),
        ], $payload);

        $token = JWT::encode($tokenPayload, $this->secretKey, $this->algorithm);

        $this->logger->info('生成访问Token', [
            'user_id' => $userId,
            'expires_at' => $expirationTime,
        ]);

        return [
            'token' => $token,
            'expires_at' => $expirationTime,
            'expires_in' => $this->tokenExpireMinutes * 60,
        ];
    }

    /**
     * 生成刷新Token
     * 
     * @param string $userId 用户ID
     * @return array 刷新Token信息
     */
    public function generateRefreshToken(string $userId): array
    {
        $issuedAt = time();
        $expirationTime = $issuedAt + ($this->refreshTokenExpireDays * 86400);

        $payload = [
            'iat' => $issuedAt,
            'exp' => $expirationTime,
            'sub' => $userId,
            'type' => 'refresh',
            'jti' => $this->generateTokenId(),
        ];

        $token = JWT::encode($payload, $this->secretKey, $this->algorithm);

        $this->logger->info('生成刷新Token', [
            'user_id' => $userId,
            'expires_at' => $expirationTime,
        ]);

        return [
            'token' => $token,
            'expires_at' => $expirationTime,
            'expires_in' => $this->refreshTokenExpireDays * 86400,
        ];
    }

    /**
     * 验证Token
     * 
     * @param string $token JWT Token
     * @return array 验证结果
     */
    public function validateToken(string $token): array
    {
        try {
            // 检查Token是否在黑名单中
            if ($this->isBlacklisted($token)) {
                return [
                    'valid' => false,
                    'error' => 'Token已被吊销',
                ];
            }

            // 解码Token
            $decoded = JWT::decode($token, new Key($this->secretKey, $this->algorithm));
            $decodedArray = (array) $decoded;

            // 检查Token类型
            if (($decodedArray['type'] ?? '') !== 'access') {
                return [
                    'valid' => false,
                    'error' => '无效的Token类型',
                ];
            }

            $this->logger->debug('Token验证成功', [
                'user_id' => $decodedArray['sub'],
            ]);

            return [
                'valid' => true,
                'user_id' => $decodedArray['sub'],
                'payload' => $decodedArray,
                'expires_at' => $decodedArray['exp'],
            ];
        } catch (\Firebase\JWT\ExpiredException $e) {
            $this->logger->warning('Token已过期', ['error' => $e->getMessage()]);
            return [
                'valid' => false,
                'error' => 'Token已过期',
            ];
        } catch (\Firebase\JWT\SignatureInvalidException $e) {
            $this->logger->warning('Token签名无效', ['error' => $e->getMessage()]);
            return [
                'valid' => false,
                'error' => 'Token签名无效',
            ];
        } catch (\Exception $e) {
            $this->logger->warning('Token验证失败', ['error' => $e->getMessage()]);
            return [
                'valid' => false,
                'error' => 'Token无效',
            ];
        }
    }

    /**
     * 验证刷新Token
     * 
     * @param string $refreshToken 刷新Token
     * @return array 验证结果
     */
    public function validateRefreshToken(string $refreshToken): array
    {
        try {
            // 检查Token是否在黑名单中
            if ($this->isBlacklisted($refreshToken)) {
                return [
                    'valid' => false,
                    'error' => '刷新Token已被吊销',
                ];
            }

            // 解码Token
            $decoded = JWT::decode($refreshToken, new Key($this->secretKey, $this->algorithm));
            $decodedArray = (array) $decoded;

            // 检查Token类型
            if (($decodedArray['type'] ?? '') !== 'refresh') {
                return [
                    'valid' => false,
                    'error' => '无效的Token类型',
                ];
            }

            return [
                'valid' => true,
                'user_id' => $decodedArray['sub'],
                'payload' => $decodedArray,
            ];
        } catch (\Exception $e) {
            $this->logger->warning('刷新Token验证失败', ['error' => $e->getMessage()]);
            return [
                'valid' => false,
                'error' => '刷新Token无效',
            ];
        }
    }

    /**
     * 刷新访问Token
     * 
     * @param string $refreshToken 刷新Token
     * @return array 新的Token信息
     */
    public function refreshAccessToken(string $refreshToken): array
    {
        $result = $this->validateRefreshToken($refreshToken);

        if (!$result['valid']) {
            return [
                'success' => false,
                'error' => $result['error'],
            ];
        }

        $userId = $result['user_id'];

        // 吊销旧的刷新Token
        $this->blacklistToken($refreshToken);

        // 生成新的Token对
        $accessToken = $this->generateToken($userId);
        $newRefreshToken = $this->generateRefreshToken($userId);

        $this->logger->info('Token已刷新', ['user_id' => $userId]);

        return [
            'success' => true,
            'access_token' => $accessToken,
            'refresh_token' => $newRefreshToken,
        ];
    }

    /**
     * 吊销Token
     * 
     * @param string $token 要吊销的Token
     * @return void
     */
    public function blacklistToken(string $token): void
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secretKey, $this->algorithm));
            $decodedArray = (array) $decoded;
            $jti = $decodedArray['jti'] ?? '';

            if (!empty($jti)) {
                $this->blacklist[$jti] = [
                    'expires_at' => $decodedArray['exp'] ?? time(),
                    'added_at' => time(),
                ];

                $this->logger->info('Token已加入黑名单', ['jti' => $jti]);
            }
        } catch (\Exception $e) {
            $this->logger->warning('吊销Token失败', ['error' => $e->getMessage()]);
        }
    }

    /**
     * 检查Token是否在黑名单中
     * 
     * @param string $token Token
     * @return bool 是否在黑名单中
     */
    private function isBlacklisted(string $token): bool
    {
        try {
            // 解码Token获取JTI（不验证签名）
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return false;
            }

            $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
            $jti = $payload['jti'] ?? '';

            if (empty($jti)) {
                return false;
            }

            // 清理过期的黑名单条目
            $this->cleanupBlacklist();

            return isset($this->blacklist[$jti]);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 清理过期的黑名单条目
     * 
     * @return void
     */
    private function cleanupBlacklist(): void
    {
        $now = time();
        foreach ($this->blacklist as $jti => $info) {
            if ($info['expires_at'] < $now) {
                unset($this->blacklist[$jti]);
            }
        }
    }

    /**
     * 检查用户权限
     * 
     * @param string $userId 用户ID
     * @param string $permission 权限标识
     * @return bool 是否有权限
     */
    public function checkPermission(string $userId, string $permission): bool
    {
        // 从缓存获取权限
        $cacheKey = "{$userId}:{$permission}";
        if (isset($this->permissionsCache[$cacheKey])) {
            return $this->permissionsCache[$cacheKey];
        }

        // 这里应该查询数据库或权限服务
        // 示例实现：假设所有用户都有基本权限
        $hasPermission = $this->loadUserPermission($userId, $permission);

        // 缓存权限结果（5分钟）
        $this->permissionsCache[$cacheKey] = $hasPermission;
        
        // 设置缓存过期
        $this->loop->addTimer(300, function () use ($cacheKey) {
            unset($this->permissionsCache[$cacheKey]);
        });

        return $hasPermission;
    }

    /**
     * 加载用户权限
     * 
     * @param string $userId 用户ID
     * @param string $permission 权限标识
     * @return bool 是否有权限
     */
    private function loadUserPermission(string $userId, string $permission): bool
    {
        // TODO: 从数据库或权限服务加载用户权限
        // 这里使用示例逻辑
        
        // 管理员拥有所有权限
        if ($this->isAdmin($userId)) {
            return true;
        }

        // 基本权限
        $basicPermissions = ['read', 'message:send'];
        if (in_array($permission, $basicPermissions)) {
            return true;
        }

        return false;
    }

    /**
     * 检查用户是否为管理员
     * 
     * @param string $userId 用户ID
     * @return bool 是否为管理员
     */
    private function isAdmin(string $userId): bool
    {
        // TODO: 从数据库查询用户角色
        // 示例：特定用户ID为管理员
        $adminIds = ['admin', 'root', 'system'];
        return in_array($userId, $adminIds);
    }

    /**
     * 获取用户角色
     * 
     * @param string $userId 用户ID
     * @return array 角色列表
     */
    public function getUserRoles(string $userId): array
    {
        // TODO: 从数据库查询用户角色
        // 示例实现
        if ($this->isAdmin($userId)) {
            return ['admin', 'user'];
        }
        return ['user'];
    }

    /**
     * 验证设备指纹
     * 
     * @param string $userId 用户ID
     * @param string $deviceFingerprint 设备指纹
     * @return bool 验证是否通过
     */
    public function validateDeviceFingerprint(string $userId, string $deviceFingerprint): bool
    {
        // TODO: 验证设备指纹是否匹配
        // 可以存储用户最近使用的设备指纹进行比对
        
        // 示例：简单的长度验证
        if (strlen($deviceFingerprint) < 10) {
            return false;
        }

        return true;
    }

    /**
     * 记录登录日志
     * 
     * @param string $userId 用户ID
     * @param string $ip IP地址
     * @param string $deviceFingerprint 设备指纹
     * @param bool $success 是否成功
     * @param string $reason 失败原因
     * @return void
     */
    public function logLoginAttempt(
        string $userId,
        string $ip,
        string $deviceFingerprint,
        bool $success,
        string $reason = ''
    ): void {
        $this->logger->info('登录尝试', [
            'user_id' => $userId,
            'ip' => $ip,
            'device_fingerprint' => $deviceFingerprint,
            'success' => $success,
            'reason' => $reason,
            'timestamp' => time(),
        ]);

        // TODO: 将登录日志写入数据库
    }

    /**
     * 生成唯一Token ID
     * 
     * @return string Token ID
     */
    private function generateTokenId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * 解析Token（不验证）
     * 
     * @param string $token JWT Token
     * @return array|null 解析后的数据
     */
    public function decodeToken(string $token): ?array
    {
        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return null;
            }

            $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
            $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

            return [
                'header' => $header,
                'payload' => $payload,
            ];
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * 获取Token剩余有效时间
     * 
     * @param string $token JWT Token
     * @return int 剩余秒数，无效Token返回0
     */
    public function getTokenRemainingTime(string $token): int
    {
        $decoded = $this->decodeToken($token);
        
        if ($decoded === null) {
            return 0;
        }

        $exp = $decoded['payload']['exp'] ?? 0;
        $remaining = $exp - time();

        return max(0, $remaining);
    }
}
