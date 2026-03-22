<?php

declare(strict_types=1);

namespace WebSocketServer\Service;

use WebSocketServer\Config;
use Redis;

class RedisService
{
    private ?Redis $redis = null;
    private array $config;
    private string $prefix;
    private bool $connected = false;

    public function __construct()
    {
        $this->config = Config::getInstance()->getRedisConfig();
        $this->prefix = $this->config['prefix'];
        $this->connect();
    }

    private function connect(): bool
    {
        try {
            $this->redis = new Redis();
            $connected = $this->redis->connect(
                $this->config['host'],
                $this->config['port'],
                2.0
            );

            if (!$connected) {
                return false;
            }

            if (!empty($this->config['password'])) {
                $this->redis->auth($this->config['password']);
            }

            $this->redis->select($this->config['database']);
            $this->connected = true;

            return true;
        } catch (\Exception $e) {
            $this->connected = false;
            return false;
        }
    }

    private function prefixKey(string $key): string
    {
        return $this->prefix . $key;
    }

    public function get(string $key): mixed
    {
        if (!$this->connected) {
            return null;
        }

        $value = $this->redis->get($this->prefixKey($key));
        
        if ($value === false) {
            return null;
        }

        $decoded = json_decode($value, true);
        return $decoded !== null ? $decoded : $value;
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        if (!$this->connected) {
            return false;
        }

        $prefixedKey = $this->prefixKey($key);
        $encodedValue = is_string($value) ? $value : json_encode($value);

        if ($ttl !== null) {
            return $this->redis->setex($prefixedKey, $ttl, $encodedValue);
        }

        return $this->redis->set($prefixedKey, $encodedValue);
    }

    public function delete(string $key): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->redis->del($this->prefixKey($key)) > 0;
    }

    public function exists(string $key): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->redis->exists($this->prefixKey($key)) > 0;
    }

    public function expire(string $key, int $ttl): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->redis->expire($this->prefixKey($key), $ttl);
    }

    public function ttl(string $key): int
    {
        if (!$this->connected) {
            return -1;
        }

        return $this->redis->ttl($this->prefixKey($key));
    }

    public function increment(string $key, int $value = 1): int
    {
        if (!$this->connected) {
            return 0;
        }

        return $this->redis->incrBy($this->prefixKey($key), $value);
    }

    public function decrement(string $key, int $value = 1): int
    {
        if (!$this->connected) {
            return 0;
        }

        return $this->redis->decrBy($this->prefixKey($key), $value);
    }

    public function hashSet(string $key, string $field, mixed $value): bool
    {
        if (!$this->connected) {
            return false;
        }

        $encodedValue = is_string($value) ? $value : json_encode($value);
        return $this->redis->hSet($this->prefixKey($key), $field, $encodedValue) !== false;
    }

    public function hashGet(string $key, string $field): mixed
    {
        if (!$this->connected) {
            return null;
        }

        $value = $this->redis->hGet($this->prefixKey($key), $field);
        
        if ($value === false) {
            return null;
        }

        $decoded = json_decode($value, true);
        return $decoded !== null ? $decoded : $value;
    }

    public function hashGetAll(string $key): array
    {
        if (!$this->connected) {
            return [];
        }

        $values = $this->redis->hGetAll($this->prefixKey($key));
        
        if ($values === false) {
            return [];
        }

        return array_map(function ($value) {
            $decoded = json_decode($value, true);
            return $decoded !== null ? $decoded : $value;
        }, $values);
    }

    public function hashDelete(string $key, string $field): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->redis->hDel($this->prefixKey($key), $field) > 0;
    }

    public function listPush(string $key, mixed $value, bool $left = false): int
    {
        if (!$this->connected) {
            return 0;
        }

        $encodedValue = is_string($value) ? $value : json_encode($value);
        $prefixedKey = $this->prefixKey($key);

        return $left 
            ? $this->redis->lPush($prefixedKey, $encodedValue)
            : $this->redis->rPush($prefixedKey, $encodedValue);
    }

    public function listPop(string $key, bool $left = false): mixed
    {
        if (!$this->connected) {
            return null;
        }

        $prefixedKey = $this->prefixKey($key);
        $value = $left 
            ? $this->redis->lPop($prefixedKey)
            : $this->redis->rPop($prefixedKey);

        if ($value === false) {
            return null;
        }

        $decoded = json_decode($value, true);
        return $decoded !== null ? $decoded : $value;
    }

    public function listRange(string $key, int $start = 0, int $end = -1): array
    {
        if (!$this->connected) {
            return [];
        }

        $values = $this->redis->lRange($this->prefixKey($key), $start, $end);
        
        if ($values === false) {
            return [];
        }

        return array_map(function ($value) {
            $decoded = json_decode($value, true);
            return $decoded !== null ? $decoded : $value;
        }, $values);
    }

    public function listLength(string $key): int
    {
        if (!$this->connected) {
            return 0;
        }

        return $this->redis->lLen($this->prefixKey($key));
    }

    public function setAdd(string $key, mixed $value): bool
    {
        if (!$this->connected) {
            return false;
        }

        $encodedValue = is_string($value) ? $value : json_encode($value);
        return $this->redis->sAdd($this->prefixKey($key), $encodedValue) > 0;
    }

    public function setRemove(string $key, mixed $value): bool
    {
        if (!$this->connected) {
            return false;
        }

        $encodedValue = is_string($value) ? $value : json_encode($value);
        return $this->redis->sRem($this->prefixKey($key), $encodedValue) > 0;
    }

    public function setMembers(string $key): array
    {
        if (!$this->connected) {
            return [];
        }

        $values = $this->redis->sMembers($this->prefixKey($key));
        
        if ($values === false) {
            return [];
        }

        return array_map(function ($value) {
            $decoded = json_decode($value, true);
            return $decoded !== null ? $decoded : $value;
        }, $values);
    }

    public function setIsMember(string $key, mixed $value): bool
    {
        if (!$this->connected) {
            return false;
        }

        $encodedValue = is_string($value) ? $value : json_encode($value);
        return $this->redis->sIsMember($this->prefixKey($key), $encodedValue);
    }

    public function publish(string $channel, string $message): bool
    {
        if (!$this->connected) {
            return false;
        }

        return $this->redis->publish($this->prefixKey($channel), $message) > 0;
    }

    public function subscribe(array $channels, callable $callback): void
    {
        if (!$this->connected) {
            return;
        }

        $prefixedChannels = array_map(fn($ch) => $this->prefixKey($ch), $channels);
        $this->redis->subscribe($prefixedChannels, function ($redis, $channel, $message) use ($callback) {
            $callback($channel, $message);
        });
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function ping(): bool
    {
        if (!$this->connected) {
            return false;
        }

        try {
            return $this->redis->ping() === '+PONG';
        } catch (\Exception $e) {
            return false;
        }
    }

    public function reconnect(): bool
    {
        $this->connected = false;
        return $this->connect();
    }

    public function getClient(): ?Redis
    {
        return $this->redis;
    }
}
