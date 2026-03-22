<?php

namespace WebSocket\Server\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use WebSocket\Server\Config\Config;
use WebSocket\Server\Logger\Logger;

/**
 * AuthManager - Authentication and Authorization
 * 认证授权管理器 - 处理JWT认证、权限控制、会话管理
 * 支持Token刷新、IP白名单、设备指纹验证
 */
class AuthManager
{
    /**
     * Generate JWT Token
     * 生成JWT Token
     * @param string $userId
     * @param array $roles
     * @param array $permissions
     * @param array $deviceInfo
     * @return string
     */
    public static function generateToken(
        string $userId,
        array $roles = ['user'],
        array $permissions = [],
        array $deviceInfo = []
    ): string {
        $now = time();
        $payload = [
            'iss' => 'websocket-server',
            'sub' => $userId,
            'iat' => $now,
            'exp' => $now + Config::JWT_EXPIRE_TIME,
            'nbf' => $now,
            'jti' => bin2hex(random_bytes(16)),
            'roles' => $roles,
            'permissions' => $permissions,
            'device_info' => $deviceInfo,
            'refresh_exp' => $now + Config::JWT_REFRESH_EXPIRE_TIME
        ];

        return JWT::encode($payload, Config::JWT_SECRET, Config::JWT_ALGORITHM);
    }

    /**
     * Verify JWT Token
     * 验证JWT Token
     * @param string $token
     * @param string $ip
     * @param string $deviceFingerprint
     * @return array|false
     */
    public static function verifyToken(string $token, string $ip = '', string $deviceFingerprint = ''): array|false
    {
        try {
            $decoded = JWT::decode($token, new Key(Config::JWT_SECRET, Config::JWT_ALGORITHM));
            $payload = (array)$decoded;

            // IP白名单验证
            if (Config::ENABLE_IP_WHITELIST && !in_array($ip, Config::IP_WHITELIST)) {
                Logger::logSecurityEvent('IP_NOT_WHITELISTED', "IP $ip not in whitelist", [
                    'ip' => $ip,
                    'whitelist' => Config::IP_WHITELIST
                ]);
                return false;
            }

            // 设备指纹验证
            if (!empty($deviceFingerprint) && isset($payload['device_info']['fingerprint'])) {
                if ($payload['device_info']['fingerprint'] !== $deviceFingerprint) {
                    Logger::logSecurityEvent('DEVICE_FINGERPRINT_MISMATCH', 'Device fingerprint mismatch', [
                        'expected' => $payload['device_info']['fingerprint'],
                        'received' => $deviceFingerprint
                    ]);
                    return false;
                }
            }

            return $payload;
        } catch (ExpiredException $e) {
            Logger::logSecurityEvent('TOKEN_EXPIRED', 'Token has expired', ['error' => $e->getMessage()]);
            return false;
        } catch (SignatureInvalidException $e) {
            Logger::logSecurityEvent('TOKEN_INVALID_SIGNATURE', 'Invalid token signature', ['error' => $e->getMessage()]);
            return false;
        } catch (\Exception $e) {
            Logger::logSecurityEvent('TOKEN_VERIFICATION_FAILED', 'Token verification failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Refresh JWT Token
     * 刷新JWT Token
     * @param string $oldToken
     * @return string|false
     */
    public static function refreshToken(string $oldToken): string|false
    {
        try {
            $decoded = JWT::decode($oldToken, new Key(Config::JWT_SECRET, Config::JWT_ALGORITHM));
            $payload = (array)$decoded;

            // 检查刷新令牌是否过期
            if (isset($payload['refresh_exp']) && $payload['refresh_exp'] < time()) {
                Logger::logSecurityEvent('REFRESH_TOKEN_EXPIRED', 'Refresh token has expired');
                return false;
            }

            // 生成新令牌
            return self::generateToken(
                $payload['sub'],
                $payload['roles'] ?? ['user'],
                $payload['permissions'] ?? [],
                $payload['device_info'] ?? []
            );
        } catch (\Exception $e) {
            Logger::logSecurityEvent('TOKEN_REFRESH_FAILED', 'Failed to refresh token', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Check if user has required role
     * 检查用户角色权限
     * @param array $payload
     * @param string $requiredRole
     * @return bool
     */
    public static function hasRole(array $payload, string $requiredRole): bool
    {
        $roles = $payload['roles'] ?? [];
        return in_array($requiredRole, $roles) || in_array('admin', $roles);
    }

    /**
     * Check if user has required permission
     * 检查用户具体权限
     * @param array $payload
     * @param string $requiredPermission
     * @return bool
     */
    public static function hasPermission(array $payload, string $requiredPermission): bool
    {
        $permissions = $payload['permissions'] ?? [];
        return in_array($requiredPermission, $permissions) || self::hasRole($payload, 'admin');
    }

    /**
     * Validate device fingerprint
     * 验证设备指纹
     * @param string $userAgent
     * @param string $ip
     * @return string
     */
    public static function generateDeviceFingerprint(string $userAgent, string $ip): string
    {
        return hash('sha256', $userAgent . $ip . Config::JWT_SECRET);
    }

    /**
     * Parse token from authorization header
     * 从请求头解析Token
     * @param array $headers
     * @return string|null
     */
    public static function parseTokenFromHeaders(array $headers): ?string
    {
        // Check for Authorization header
        if (isset($headers['Authorization'])) {
            $authHeader = $headers['Authorization'];
            if (str_starts_with($authHeader, 'Bearer ')) {
                return substr($authHeader, 7);
            }
        }

        // Check for Sec-WebSocket-Protocol (common in WebSocket auth)
        if (isset($headers['Sec-WebSocket-Protocol'])) {
            $protocols = explode(',', $headers['Sec-WebSocket-Protocol']);
            foreach ($protocols as $protocol) {
                $protocol = trim($protocol);
                if (str_starts_with($protocol, 'token.')) {
                    return substr($protocol, 6);
                }
            }
        }

        return null;
    }

    /**
     * Authenticate connection
     * 认证连接
     * @param array $headers
     * @param string $ip
     * @param string $userAgent
     * @return array|false
     */
    public static function authenticateConnection(array $headers, string $ip, string $userAgent): array|false
    {
        $token = self::parseTokenFromHeaders($headers);

        if (!$token) {
            Logger::logSecurityEvent('MISSING_TOKEN', 'No authentication token provided', ['ip' => $ip]);
            return false;
        }

        $deviceFingerprint = self::generateDeviceFingerprint($userAgent, $ip);
        $payload = self::verifyToken($token, $ip, $deviceFingerprint);

        if (!$payload) {
            return false;
        }

        Logger::info('Connection authenticated', [
            'user_id' => $payload['sub'],
            'roles' => $payload['roles'],
            'ip' => $ip
        ]);

        return $payload;
    }
}
