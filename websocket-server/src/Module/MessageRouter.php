<?php

declare(strict_types=1);

namespace WebSocketServer\Module;

use WebSocketServer\Exception\MessageException;
use WebSocketServer\Service\RedisService;

class MessageRouter
{
    private array $handlers = [];
    private array $middlewares = [];
    private ?RedisService $redisService = null;
    private ?ConnectionManager $connectionManager = null;

    public function __construct(?RedisService $redisService = null, ?ConnectionManager $connectionManager = null)
    {
        $this->redisService = $redisService;
        $this->connectionManager = $connectionManager;
    }

    public function registerHandler(string $type, callable $handler): self
    {
        $this->handlers[$type] = $handler;
        return $this;
    }

    public function registerMiddleware(callable $middleware): self
    {
        $this->middlewares[] = $middleware;
        return $this;
    }

    public function route(int $fd, string $payload, bool $isBinary = false): void
    {
        if ($isBinary) {
            $this->handleBinary($fd, $payload);
            return;
        }

        $data = $this->decodeMessage($payload);
        
        foreach ($this->middlewares as $middleware) {
            $result = $middleware($fd, $data);
            if ($result === false) {
                return;
            }
        }

        $type = $data['type'] ?? 'message';
        $handler = $this->handlers[$type] ?? null;

        if ($handler !== null) {
            $handler($fd, $data);
        } else {
            $this->handleDefault($fd, $data);
        }
    }

    private function decodeMessage(string $payload): array
    {
        $data = json_decode($payload, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw MessageException::invalidFormat('Invalid JSON: ' . json_last_error_msg());
        }

        if (!is_array($data)) {
            throw MessageException::invalidFormat('Message must be a JSON object');
        }

        return $data;
    }

    private function handleBinary(int $fd, string $payload): void
    {
        $handler = $this->handlers['binary'] ?? null;

        if ($handler !== null) {
            $handler($fd, $payload);
        } else {
            $this->handleDefault($fd, ['type' => 'binary', 'data' => $payload]);
        }
    }

    private function handleDefault(int $fd, array $data): void
    {
        $handler = $this->handlers['default'] ?? null;

        if ($handler !== null) {
            $handler($fd, $data);
        }
    }

    public function sendToUser(int|string $userId, array $message): int
    {
        if (!$this->connectionManager) {
            return 0;
        }

        $fds = $this->connectionManager->getConnectionsByUser($userId);
        $sent = 0;

        foreach ($fds as $fd) {
            if ($this->sendToConnection($fd, $message)) {
                $sent++;
            }
        }

        return $sent;
    }

    public function sendToGroup(string $group, array $message, ?int $excludeFd = null): int
    {
        if (!$this->connectionManager) {
            return 0;
        }

        $members = $this->connectionManager->getGroupMembers($group);
        $sent = 0;

        foreach ($members as $fd) {
            if ($excludeFd !== null && $fd === $excludeFd) {
                continue;
            }
            if ($this->sendToConnection($fd, $message)) {
                $sent++;
            }
        }

        return $sent;
    }

    public function broadcast(array $message, ?array $excludeFds = null): int
    {
        if (!$this->connectionManager) {
            return 0;
        }

        $connections = $this->connectionManager->getAllConnections();
        $sent = 0;

        foreach ($connections as $fd => $connection) {
            if ($excludeFds && in_array($fd, $excludeFds)) {
                continue;
            }
            if ($this->sendToConnection($fd, $message)) {
                $sent++;
            }
        }

        return $sent;
    }

    public function sendToConnection(int $fd, array $message): bool
    {
        $handler = $this->handlers['_send'] ?? null;

        if ($handler !== null) {
            return $handler($fd, $message);
        }

        return false;
    }

    public function publishToChannel(string $channel, array $message): bool
    {
        if (!$this->redisService) {
            return false;
        }

        return $this->redisService->publish($channel, json_encode($message));
    }

    public function subscribeToChannel(string $channel, callable $callback): void
    {
        if ($this->redisService) {
            $this->redisService->subscribe($channel, $callback);
        }
    }

    public function getHandlers(): array
    {
        return array_keys($this->handlers);
    }

    public function hasHandler(string $type): bool
    {
        return isset($this->handlers[$type]);
    }

    public function removeHandler(string $type): self
    {
        unset($this->handlers[$type]);
        return $this;
    }

    public function clearHandlers(): self
    {
        $this->handlers = [];
        return $this;
    }
}
