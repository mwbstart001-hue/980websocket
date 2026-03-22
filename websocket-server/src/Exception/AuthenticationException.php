<?php

declare(strict_types=1);

namespace WebSocketServer\Exception;

class AuthenticationException extends WebSocketException
{
    public static function invalidToken(string $reason = '', array $context = []): self
    {
        return new self("Invalid token: {$reason}", 4001, null, $context);
    }

    public static function expiredToken(array $context = []): self
    {
        return new self('Token has expired', 4002, null, $context);
    }

    public static function missingToken(array $context = []): self
    {
        return new self('Authentication token is required', 4003, null, $context);
    }

    public static function permissionDenied(string $resource, array $context = []): self
    {
        return new self(
            "Permission denied for resource: {$resource}",
            4004,
            null,
            array_merge($context, ['resource' => $resource])
        );
    }

    public static function ipBlocked(string $ip, array $context = []): self
    {
        return new self(
            "IP address is blocked: {$ip}",
            4005,
            null,
            array_merge($context, ['ip' => $ip])
        );
    }
}
