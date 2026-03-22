<?php

declare(strict_types=1);

namespace WebSocketServer\Protocol;

class Handshake
{
    private const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public static function parseHeaders(string $request): array
    {
        $headers = [];
        $lines = explode("\r\n", $request);
        
        $firstLine = array_shift($lines);
        $parts = explode(' ', $firstLine);
        if (count($parts) >= 3) {
            $headers['method'] = $parts[0];
            $headers['path'] = $parts[1];
            $headers['protocol'] = $parts[2];
        }

        foreach ($lines as $line) {
            if (empty($line)) {
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $key = strtolower(trim($parts[0]));
                $value = trim($parts[1]);
                $headers[$key] = $value;
            }
        }

        return $headers;
    }

    public static function validateHandshake(array $headers): bool
    {
        $requiredHeaders = ['host', 'upgrade', 'connection', 'sec-websocket-key', 'sec-websocket-version'];
        
        foreach ($requiredHeaders as $header) {
            if (!isset($headers[$header])) {
                return false;
            }
        }

        if (strtolower($headers['upgrade']) !== 'websocket') {
            return false;
        }

        if (strpos(strtolower($headers['connection']), 'upgrade') === false) {
            return false;
        }

        if ($headers['sec-websocket-version'] !== '13') {
            return false;
        }

        return true;
    }

    public static function createAcceptKey(string $clientKey): string
    {
        return base64_encode(sha1($clientKey . self::GUID, true));
    }

    public static function createResponse(string $clientKey, array $additionalHeaders = []): string
    {
        $acceptKey = self::createAcceptKey($clientKey);
        
        $response = "HTTP/1.1 101 Switching Protocols\r\n";
        $response .= "Upgrade: websocket\r\n";
        $response .= "Connection: Upgrade\r\n";
        $response .= "Sec-WebSocket-Accept: {$acceptKey}\r\n";
        
        foreach ($additionalHeaders as $name => $value) {
            $response .= "{$name}: {$value}\r\n";
        }
        
        $response .= "\r\n";
        
        return $response;
    }

    public static function createErrorResponse(int $code, string $message): string
    {
        return "HTTP/1.1 {$code} {$message}\r\n" .
               "Content-Type: text/plain\r\n" .
               "Content-Length: " . strlen($message) . "\r\n" .
               "\r\n" .
               $message;
    }

    public static function parseQueryString(string $path): array
    {
        $query = [];
        $parts = parse_url($path);
        
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        
        return [
            'path' => $parts['path'] ?? '/',
            'query' => $query,
        ];
    }
}
