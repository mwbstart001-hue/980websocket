<?php

declare(strict_types=1);

namespace WebSocketServer\Protocol;

class WebSocketFrame
{
    public const OPCODE_CONTINUATION = 0x0;
    public const OPCODE_TEXT = 0x1;
    public const OPCODE_BINARY = 0x2;
    public const OPCODE_CLOSE = 0x8;
    public const OPCODE_PING = 0x9;
    public const OPCODE_PONG = 0xA;

    private bool $fin;
    private int $opcode;
    private string $payload;

    public function __construct(bool $fin, int $opcode, string $payload)
    {
        $this->fin = $fin;
        $this->opcode = $opcode;
        $this->payload = $payload;
    }

    public static function decode(string $data): self
    {
        if (strlen($data) < 2) {
            throw new \InvalidArgumentException('Frame data too short');
        }

        $byte1 = ord($data[0]);
        $byte2 = ord($data[1]);

        $fin = ($byte1 & 0x80) !== 0;
        $opcode = $byte1 & 0x0F;
        $masked = ($byte2 & 0x80) !== 0;
        $payloadLen = $byte2 & 0x7F;

        $offset = 2;

        if ($payloadLen === 126) {
            if (strlen($data) < 4) {
                throw new \InvalidArgumentException('Frame data too short for extended length');
            }
            $payloadLen = unpack('n', substr($data, 2, 2))[1];
            $offset = 4;
        } elseif ($payloadLen === 127) {
            if (strlen($data) < 10) {
                throw new \InvalidArgumentException('Frame data too short for extended length');
            }
            $payloadLen = unpack('J', substr($data, 2, 8))[1];
            $offset = 10;
        }

        $mask = '';
        if ($masked) {
            if (strlen($data) < $offset + 4) {
                throw new \InvalidArgumentException('Frame data too short for mask');
            }
            $mask = substr($data, $offset, 4);
            $offset += 4;
        }

        if (strlen($data) < $offset + $payloadLen) {
            throw new \InvalidArgumentException('Frame data incomplete');
        }

        $payload = substr($data, $offset, $payloadLen);

        if ($masked) {
            $payload = self::applyMask($payload, $mask);
        }

        return new self($fin, $opcode, $payload);
    }

    public function encode(bool $masked = false): string
    {
        $frame = '';
        $payloadLen = strlen($this->payload);

        $byte1 = $this->opcode;
        if ($this->fin) {
            $byte1 |= 0x80;
        }
        $frame .= chr($byte1);

        if ($payloadLen <= 125) {
            $byte2 = $payloadLen;
        } elseif ($payloadLen <= 65535) {
            $byte2 = 126;
        } else {
            $byte2 = 127;
        }

        if ($masked) {
            $byte2 |= 0x80;
        }
        $frame .= chr($byte2);

        if ($payloadLen > 125 && $payloadLen <= 65535) {
            $frame .= pack('n', $payloadLen);
        } elseif ($payloadLen > 65535) {
            $frame .= pack('J', $payloadLen);
        }

        if ($masked) {
            $mask = random_bytes(4);
            $frame .= $mask;
            $frame .= self::applyMask($this->payload, $mask);
        } else {
            $frame .= $this->payload;
        }

        return $frame;
    }

    private static function applyMask(string $data, string $mask): string
    {
        $result = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $result .= $data[$i] ^ $mask[$i % 4];
        }
        return $result;
    }

    public function isFin(): bool
    {
        return $this->fin;
    }

    public function getOpcode(): int
    {
        return $this->opcode;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function isText(): bool
    {
        return $this->opcode === self::OPCODE_TEXT;
    }

    public function isBinary(): bool
    {
        return $this->opcode === self::OPCODE_BINARY;
    }

    public function isClose(): bool
    {
        return $this->opcode === self::OPCODE_CLOSE;
    }

    public function isPing(): bool
    {
        return $this->opcode === self::OPCODE_PING;
    }

    public function isPong(): bool
    {
        return $this->opcode === self::OPCODE_PONG;
    }

    public static function createTextFrame(string $data, bool $fin = true): self
    {
        return new self($fin, self::OPCODE_TEXT, $data);
    }

    public static function createBinaryFrame(string $data, bool $fin = true): self
    {
        return new self($fin, self::OPCODE_BINARY, $data);
    }

    public static function createCloseFrame(int $code = 1000, string $reason = ''): self
    {
        $payload = pack('n', $code) . $reason;
        return new self(true, self::OPCODE_CLOSE, $payload);
    }

    public static function createPingFrame(string $data = ''): self
    {
        return new self(true, self::OPCODE_PING, $data);
    }

    public static function createPongFrame(string $data = ''): self
    {
        return new self(true, self::OPCODE_PONG, $data);
    }
}
