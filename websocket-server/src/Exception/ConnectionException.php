<?php

declare(strict_types=1);

namespace WebSocketServer\Exception;

class ConnectionException extends WebSocketException
{
    public static function failed(string $reason, array $context = []): self
    {
        return new self("Connection failed: {$reason}", 1001, null, $context);
    }

    public static function timeout(int $fd, array $context = []): self
    {
        return new self("Connection timeout for fd: {$fd}", 1002, null, array_merge($context, ['fd' => $fd]));
    }

    public static function limitExceeded(string $type, int $limit, array $context = []): self
    {
        return new self(
            "Connection limit exceeded: {$type} (limit: {$limit})",
            1003,
            null,
            array_merge($context, ['type' => $type, 'limit' => $limit])
        );
    }
}
