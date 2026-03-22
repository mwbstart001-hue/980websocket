<?php

declare(strict_types=1);

namespace WebSocketServer\Exception;

class MessageException extends WebSocketException
{
    public static function invalidFormat(string $reason, array $context = []): self
    {
        return new self("Invalid message format: {$reason}", 5001, null, $context);
    }

    public static function tooLarge(int $size, int $maxSize, array $context = []): self
    {
        return new self(
            "Message too large: {$size} bytes (max: {$maxSize})",
            5002,
            null,
            array_merge($context, ['size' => $size, 'max_size' => $maxSize])
        );
    }

    public static function rateLimited(int $limit, array $context = []): self
    {
        return new self(
            "Rate limit exceeded: {$limit} messages per second",
            5003,
            null,
            array_merge($context, ['limit' => $limit])
        );
    }

    public static function routingFailed(string $reason, array $context = []): self
    {
        return new self("Message routing failed: {$reason}", 5004, null, $context);
    }
}
