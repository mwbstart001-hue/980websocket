<?php

declare(strict_types=1);

namespace WebSocketServer\Module;

class ConnectionManager
{
    private array $connections = [];
    private array $userConnections = [];
    private array $ipConnections = [];
    private array $groups = [];
    private array $connectionGroups = [];

    public function addConnection(int $fd, string $ip, int $port, bool $isSSL = false): void
    {
        $this->connections[$fd] = [
            'fd' => $fd,
            'ip' => $ip,
            'port' => $port,
            'is_ssl' => $isSSL,
            'connected_at' => time(),
            'handshake_complete' => false,
            'user_id' => null,
            'user_data' => null,
            'groups' => [],
        ];

        if (!isset($this->ipConnections[$ip])) {
            $this->ipConnections[$ip] = [];
        }
        $this->ipConnections[$ip][$fd] = true;
    }

    public function removeConnection(int $fd): void
    {
        if (!isset($this->connections[$fd])) {
            return;
        }

        $connection = $this->connections[$fd];
        $ip = $connection['ip'];
        $userId = $connection['user_id'];
        $groups = $connection['groups'] ?? [];

        unset($this->connections[$fd]);

        if (isset($this->ipConnections[$ip][$fd])) {
            unset($this->ipConnections[$ip][$fd]);
            if (empty($this->ipConnections[$ip])) {
                unset($this->ipConnections[$ip]);
            }
        }

        if ($userId !== null && isset($this->userConnections[$userId][$fd])) {
            unset($this->userConnections[$userId][$fd]);
            if (empty($this->userConnections[$userId])) {
                unset($this->userConnections[$userId]);
            }
        }

        foreach ($groups as $group) {
            $this->removeFromGroup($fd, $group);
        }

        unset($this->connectionGroups[$fd]);
    }

    public function setHandshakeComplete(int $fd): void
    {
        if (isset($this->connections[$fd])) {
            $this->connections[$fd]['handshake_complete'] = true;
        }
    }

    public function setConnectionAuth(int $fd, array $user): void
    {
        if (!isset($this->connections[$fd])) {
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $this->connections[$fd]['user_id'] = $userId;
        $this->connections[$fd]['user_data'] = $user;

        if ($userId !== null) {
            if (!isset($this->userConnections[$userId])) {
                $this->userConnections[$userId] = [];
            }
            $this->userConnections[$userId][$fd] = true;
        }
    }

    public function getConnection(int $fd): ?array
    {
        return $this->connections[$fd] ?? null;
    }

    public function hasConnection(int $fd): bool
    {
        return isset($this->connections[$fd]);
    }

    public function getAllConnections(): array
    {
        return $this->connections;
    }

    public function getConnectionCount(): int
    {
        return count($this->connections);
    }

    public function getConnectionsByIP(string $ip): array
    {
        if (!isset($this->ipConnections[$ip])) {
            return [];
        }
        return array_keys($this->ipConnections[$ip]);
    }

    public function getIPConnectionCount(string $ip): int
    {
        return count($this->ipConnections[$ip] ?? []);
    }

    public function getConnectionsByUser(int|string $userId): array
    {
        if (!isset($this->userConnections[$userId])) {
            return [];
        }
        return array_keys($this->userConnections[$userId]);
    }

    public function getUserConnectionCount(int|string $userId): int
    {
        return count($this->userConnections[$userId] ?? []);
    }

    public function joinGroup(int $fd, string $group): bool
    {
        if (!isset($this->connections[$fd])) {
            return false;
        }

        if (!isset($this->groups[$group])) {
            $this->groups[$group] = [];
        }

        $this->groups[$group][$fd] = true;

        if (!isset($this->connectionGroups[$fd])) {
            $this->connectionGroups[$fd] = [];
        }
        $this->connectionGroups[$fd][$group] = true;

        $this->connections[$fd]['groups'][$group] = true;

        return true;
    }

    public function leaveGroup(int $fd, string $group): bool
    {
        if (!isset($this->connections[$fd])) {
            return false;
        }

        if (isset($this->groups[$group][$fd])) {
            unset($this->groups[$group][$fd]);
            if (empty($this->groups[$group])) {
                unset($this->groups[$group]);
            }
        }

        if (isset($this->connectionGroups[$fd][$group])) {
            unset($this->connectionGroups[$fd][$group]);
            if (empty($this->connectionGroups[$fd])) {
                unset($this->connectionGroups[$fd]);
            }
        }

        if (isset($this->connections[$fd]['groups'][$group])) {
            unset($this->connections[$fd]['groups'][$group]);
        }

        return true;
    }

    private function removeFromGroup(int $fd, string $group): void
    {
        if (isset($this->groups[$group][$fd])) {
            unset($this->groups[$group][$fd]);
            if (empty($this->groups[$group])) {
                unset($this->groups[$group]);
            }
        }
    }

    public function getGroupMembers(string $group): array
    {
        if (!isset($this->groups[$group])) {
            return [];
        }
        return array_keys($this->groups[$group]);
    }

    public function getGroupCount(string $group): int
    {
        return count($this->groups[$group] ?? []);
    }

    public function getConnectionGroups(int $fd): array
    {
        if (!isset($this->connectionGroups[$fd])) {
            return [];
        }
        return array_keys($this->connectionGroups[$fd]);
    }

    public function updateConnectionData(int $fd, array $data): bool
    {
        if (!isset($this->connections[$fd])) {
            return false;
        }

        $this->connections[$fd] = array_merge($this->connections[$fd], $data);
        return true;
    }

    public function setConnectionMetadata(int $fd, string $key, mixed $value): bool
    {
        if (!isset($this->connections[$fd])) {
            return false;
        }

        if (!isset($this->connections[$fd]['metadata'])) {
            $this->connections[$fd]['metadata'] = [];
        }

        $this->connections[$fd]['metadata'][$key] = $value;
        return true;
    }

    public function getConnectionMetadata(int $fd, string $key, mixed $default = null): mixed
    {
        return $this->connections[$fd]['metadata'][$key] ?? $default;
    }

    public function getStatistics(): array
    {
        $sslCount = 0;
        $authenticatedCount = 0;
        $totalConnections = count($this->connections);

        foreach ($this->connections as $connection) {
            if ($connection['is_ssl']) {
                $sslCount++;
            }
            if ($connection['user_id'] !== null) {
                $authenticatedCount++;
            }
        }

        return [
            'total_connections' => $totalConnections,
            'ssl_connections' => $sslCount,
            'non_ssl_connections' => $totalConnections - $sslCount,
            'authenticated_connections' => $authenticatedCount,
            'anonymous_connections' => $totalConnections - $authenticatedCount,
            'unique_ips' => count($this->ipConnections),
            'unique_users' => count($this->userConnections),
            'active_groups' => count($this->groups),
        ];
    }

    public function cleanupStaleConnections(int $timeout = 300): array
    {
        $now = time();
        $staleFds = [];

        foreach ($this->connections as $fd => $connection) {
            if (!$connection['handshake_complete']) {
                $elapsed = $now - $connection['connected_at'];
                if ($elapsed > $timeout) {
                    $staleFds[] = $fd;
                }
            }
        }

        foreach ($staleFds as $fd) {
            $this->removeConnection($fd);
        }

        return $staleFds;
    }
}
