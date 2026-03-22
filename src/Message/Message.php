<?php

namespace WebSocket\Server\Message;

use WebSocket\Server\Config\Config;

/**
 * Message - Message data structure and serialization
 * 消息数据结构 - 包含消息类型、内容、发送者、接收者等信息
 * 支持序列化和反序列化，以及消息验证
 */
class Message
{
    // 消息类型常量
    public const TYPE_TEXT = 'text';
    public const TYPE_BINARY = 'binary';
    public const TYPE_HEARTBEAT = 'heartbeat';
    public const TYPE_ACK = 'ack';
    public const TYPE_ERROR = 'error';
    public const TYPE_SYSTEM = 'system';
    public const TYPE_COMMAND = 'command';

    // 消息目标类型
    public const TARGET_SINGLE = 'single';      // 点对点
    public const TARGET_BROADCAST = 'broadcast'; // 广播
    public const TARGET_GROUP = 'group';         // 组播
    public const TARGET_USER = 'user';           // 用户所有设备

    private string $id;
    private string $type;
    private string $targetType;
    private ?string $targetId = null;
    private ?string $senderId = null;
    private mixed $content;
    private int $timestamp;
    private ?string $signature = null;
    private array $metadata = [];

    public function __construct()
    {
        $this->id = $this->generateMessageId();
        $this->timestamp = time();
    }

    /**
     * Generate unique message ID
     * 生成唯一消息ID
     * @return string
     */
    private function generateMessageId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Create a new message
     * 创建新消息
     * @param string $type
     * @param mixed $content
     * @param string $targetType
     * @param string|null $targetId
     * @return Message
     */
    public static function create(
        string $type,
        mixed $content,
        string $targetType = self::TARGET_SINGLE,
        ?string $targetId = null
    ): self {
        $message = new self();
        $message->setType($type);
        $message->setContent($content);
        $message->setTargetType($targetType);
        $message->setTargetId($targetId);
        return $message;
    }

    /**
     * Parse JSON string to Message object
     * 解析JSON字符串为Message对象
     * @param string $json
     * @return Message|null
     */
    public static function parse(string $json): ?self
    {
        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }

        $message = new self();

        if (isset($data['id'])) {
            $message->setId($data['id']);
        }
        if (isset($data['type'])) {
            $message->setType($data['type']);
        }
        if (isset($data['target_type'])) {
            $message->setTargetType($data['target_type']);
        }
        if (isset($data['target_id'])) {
            $message->setTargetId($data['target_id']);
        }
        if (isset($data['sender_id'])) {
            $message->setSenderId($data['sender_id']);
        }
        if (isset($data['content'])) {
            $message->setContent($data['content']);
        }
        if (isset($data['timestamp'])) {
            $message->setTimestamp($data['timestamp']);
        }
        if (isset($data['signature'])) {
            $message->setSignature($data['signature']);
        }
        if (isset($data['metadata']) && is_array($data['metadata'])) {
            foreach ($data['metadata'] as $key => $value) {
                $message->addMetadata($key, $value);
            }
        }

        return $message;
    }

    /**
     * Convert message to JSON string
     * 转换消息为JSON字符串
     * @return string
     */
    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_UNICODE);
    }

    /**
     * Convert message to array
     * 转换消息为数组
     * @return array
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'target_type' => $this->targetType,
            'target_id' => $this->targetId,
            'sender_id' => $this->senderId,
            'content' => $this->content,
            'timestamp' => $this->timestamp,
            'signature' => $this->signature,
            'metadata' => $this->metadata
        ];
    }

    /**
     * Verify message signature
     * 验证消息签名
     * @return bool
     */
    public function verifySignature(): bool
    {
        if (!$this->signature) {
            return false;
        }

        $data = $this->id . $this->type . $this->targetType . $this->targetId . $this->senderId . $this->timestamp;
        $expectedSignature = hash_hmac('sha256', $data, Config::JWT_SECRET);

        return hash_equals($expectedSignature, $this->signature);
    }

    /**
     * Sign the message
     * 对消息进行签名
     */
    public function sign(): void
    {
        $data = $this->id . $this->type . $this->targetType . $this->targetId . $this->senderId . $this->timestamp;
        $this->signature = hash_hmac('sha256', $data, Config::JWT_SECRET);
    }

    /**
     * Validate message content
     * 验证消息内容
     * @return bool
     */
    public function validate(): bool
    {
        // 检查消息大小
        $contentLength = strlen(json_encode($this->content));
        if ($contentLength > Config::MAX_MESSAGE_SIZE) {
            return false;
        }

        // 检查必要字段
        if (empty($this->type)) {
            return false;
        }

        // 根据目标类型检查目标ID
        if (in_array($this->targetType, [self::TARGET_SINGLE, self::TARGET_GROUP, self::TARGET_USER])) {
            if (empty($this->targetId)) {
                return false;
            }
        }

        // XSS防护 - 转义HTML内容
        if (Config::ENABLE_XSS_PROTECTION && is_string($this->content)) {
            $this->content = htmlspecialchars($this->content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return true;
    }

    /**
     * Encrypt message content
     * 加密消息内容
     * @return bool
     */
    public function encryptContent(): bool
    {
        if (!Config::ENABLE_MESSAGE_ENCRYPTION || !is_string($this->content)) {
            return false;
        }

        $key = substr(Config::ENCRYPTION_KEY, 0, 32);
        $nonce = random_bytes(12);
        $ciphertext = openssl_encrypt(
            $this->content,
            Config::ENCRYPTION_METHOD,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );

        if ($ciphertext === false) {
            return false;
        }

        $this->content = base64_encode($nonce . $tag . $ciphertext);
        $this->addMetadata('encrypted', true);

        return true;
    }

    /**
     * Decrypt message content
     * 解密消息内容
     * @return bool
     */
    public function decryptContent(): bool
    {
        if (!Config::ENABLE_MESSAGE_ENCRYPTION || !is_string($this->content)) {
            return false;
        }

        $decoded = base64_decode($this->content);
        if ($decoded === false) {
            return false;
        }

        $key = substr(Config::ENCRYPTION_KEY, 0, 32);
        $nonce = substr($decoded, 0, 12);
        $tag = substr($decoded, 12, 16);
        $ciphertext = substr($decoded, 28);

        $plaintext = openssl_decrypt(
            $ciphertext,
            Config::ENCRYPTION_METHOD,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );

        if ($plaintext === false) {
            return false;
        }

        $this->content = $plaintext;
        return true;
    }

    // Getters and Setters

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = $id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    public function getTargetType(): string
    {
        return $this->targetType;
    }

    public function setTargetType(string $targetType): void
    {
        $this->targetType = $targetType;
    }

    public function getTargetId(): ?string
    {
        return $this->targetId;
    }

    public function setTargetId(?string $targetId): void
    {
        $this->targetId = $targetId;
    }

    public function getSenderId(): ?string
    {
        return $this->senderId;
    }

    public function setSenderId(?string $senderId): void
    {
        $this->senderId = $senderId;
    }

    public function getContent(): mixed
    {
        return $this->content;
    }

    public function setContent(mixed $content): void
    {
        $this->content = $content;
    }

    public function getTimestamp(): int
    {
        return $this->timestamp;
    }

    public function setTimestamp(int $timestamp): void
    {
        $this->timestamp = $timestamp;
    }

    public function getSignature(): ?string
    {
        return $this->signature;
    }

    public function setSignature(?string $signature): void
    {
        $this->signature = $signature;
    }

    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function addMetadata(string $key, mixed $value): void
    {
        $this->metadata[$key] = $value;
    }

    public function removeMetadata(string $key): void
    {
        unset($this->metadata[$key]);
    }

    public function getMetadataValue(string $key, mixed $default = null): mixed
    {
        return $this->metadata[$key] ?? $default;
    }
}
