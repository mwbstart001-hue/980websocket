<?php

declare(strict_types=1);

namespace WebSocketServer\Security;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use WebSocketServer\Config;
use WebSocketServer\Exception\AuthenticationException;

class JwtAuth
{
    private string $secret;
    private string $algorithm;
    private int $expire;
    private int $refreshExpire;
    private array $blacklist = [];

    public function __construct()
    {
        $config = Config::getInstance();
        $jwtConfig = $config->getJwtConfig();
        
        $this->secret = $jwtConfig['secret'];
        $this->algorithm = $jwtConfig['algorithm'];
        $this->expire = $jwtConfig['expire'];
        $this->refreshExpire = $jwtConfig['refresh_expire'];
    }

    public function generateToken(array $userData, bool $isRefresh = false): string
    {
        $now = time();
        $exp = $isRefresh ? $now + $this->refreshExpire : $now + $this->expire;

        $payload = [
            'iat' => $now,
            'exp' => $exp,
            'nbf' => $now,
            'jti' => $this->generateJti(),
            'data' => [
                'user_id' => $userData['user_id'] ?? $userData['id'] ?? null,
                'username' => $userData['username'] ?? null,
                'roles' => $userData['roles'] ?? [],
                'permissions' => $userData['permissions'] ?? [],
            ],
            'type' => $isRefresh ? 'refresh' : 'access',
        ];

        return JWT::encode($payload, $this->secret, $this->algorithm);
    }

    public function generateTokenPair(array $userData): array
    {
        return [
            'access_token' => $this->generateToken($userData, false),
            'refresh_token' => $this->generateToken($userData, true),
            'expires_in' => $this->expire,
            'token_type' => 'Bearer',
        ];
    }

    public function validateToken(string $token): array
    {
        if ($this->isBlacklisted($token)) {
            throw AuthenticationException::invalidToken('Token is blacklisted');
        }

        try {
            $decoded = JWT::decode($token, new Key($this->secret, $this->algorithm));
            
            if ($decoded->type === 'refresh') {
                throw AuthenticationException::invalidToken('Cannot use refresh token for access');
            }

            return [
                'valid' => true,
                'user' => (array)$decoded->data,
                'jti' => $decoded->jti,
                'exp' => $decoded->exp,
            ];
        } catch (ExpiredException $e) {
            throw AuthenticationException::expiredToken();
        } catch (SignatureInvalidException $e) {
            throw AuthenticationException::invalidToken('Invalid signature');
        } catch (\Exception $e) {
            throw AuthenticationException::invalidToken($e->getMessage());
        }
    }

    public function refreshToken(string $refreshToken): array
    {
        if ($this->isBlacklisted($refreshToken)) {
            throw AuthenticationException::invalidToken('Refresh token is blacklisted');
        }

        try {
            $decoded = JWT::decode($refreshToken, new Key($this->secret, $this->algorithm));
            
            if ($decoded->type !== 'refresh') {
                throw AuthenticationException::invalidToken('Not a refresh token');
            }

            $this->blacklist($refreshToken);

            $userData = (array)$decoded->data;
            return $this->generateTokenPair($userData);
        } catch (ExpiredException $e) {
            throw AuthenticationException::expiredToken();
        } catch (\Exception $e) {
            throw AuthenticationException::invalidToken($e->getMessage());
        }
    }

    public function blacklist(string $token): void
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, $this->algorithm));
            $this->blacklist[$decoded->jti] = $decoded->exp;
        } catch (\Exception $e) {
        }
    }

    public function isBlacklisted(string $token): bool
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, $this->algorithm));
            return isset($this->blacklist[$decoded->jti]);
        } catch (\Exception $e) {
            return true;
        }
    }

    public function cleanupBlacklist(): int
    {
        $now = time();
        $cleaned = 0;

        foreach ($this->blacklist as $jti => $exp) {
            if ($exp < $now) {
                unset($this->blacklist[$jti]);
                $cleaned++;
            }
        }

        return $cleaned;
    }

    private function generateJti(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function extractTokenFromHeader(string $header): ?string
    {
        if (preg_match('/Bearer\s+(.*)$/i', $header, $matches)) {
            return $matches[1];
        }
        return null;
    }

    public function hasPermission(array $user, string $permission): bool
    {
        $permissions = $user['permissions'] ?? [];
        return in_array($permission, $permissions) || in_array('*', $permissions);
    }

    public function hasRole(array $user, string $role): bool
    {
        $roles = $user['roles'] ?? [];
        return in_array($role, $roles) || in_array('admin', $roles);
    }

    public function checkResourceAccess(array $user, string $resource, string $action = 'read'): bool
    {
        $permission = "{$resource}.{$action}";
        return $this->hasPermission($user, $permission) || $this->hasPermission($user, "{$resource}.*");
    }
}
