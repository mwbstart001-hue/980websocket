<?php

declare(strict_types=1);

class WebSocketClient
{
    private $socket;
    private string $host;
    private int $port;
    private bool $connected = false;
    private string $buffer = '';

    public function __construct(string $host, int $port)
    {
        $this->host = $host;
        $this->port = $port;
    }

    public function connect(string $path = '/', ?string $token = null): bool
    {
        $this->socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($this->socket === false) {
            return false;
        }

        if (!socket_connect($this->socket, $this->host, $this->port)) {
            return false;
        }

        $key = base64_encode(random_bytes(16));
        
        $query = $token ? "?token={$token}" : '';
        $request = "GET {$path}{$query} HTTP/1.1\r\n";
        $request .= "Host: {$this->host}:{$this->port}\r\n";
        $request .= "Upgrade: websocket\r\n";
        $request .= "Connection: Upgrade\r\n";
        $request .= "Sec-WebSocket-Key: {$key}\r\n";
        $request .= "Sec-WebSocket-Version: 13\r\n";
        $request .= "\r\n";

        socket_write($this->socket, $request);

        $response = '';
        while (($data = socket_read($this->socket, 1024)) !== false) {
            $response .= $data;
            if (strpos($response, "\r\n\r\n") !== false) {
                break;
            }
        }

        if (strpos($response, 'HTTP/1.1 101') === false) {
            return false;
        }

        $this->connected = true;
        return true;
    }

    public function send(array $data): bool
    {
        if (!$this->connected) {
            return false;
        }

        $payload = json_encode($data);
        $frame = $this->encodeFrame($payload);
        
        return socket_write($this->socket, $frame) !== false;
    }

    public function receive(?int $timeout = 5): ?array
    {
        if (!$this->connected) {
            return null;
        }

        socket_set_nonblock($this->socket);
        
        $read = [$this->socket];
        $write = [];
        $except = [];
        
        $changed = socket_select($read, $write, $except, $timeout);
        
        if ($changed === 0) {
            return null;
        }

        $data = socket_read($this->socket, 8192);
        if ($data === false || $data === '') {
            return null;
        }

        $this->buffer .= $data;
        
        $message = $this->decodeFrame();
        if ($message === null) {
            return null;
        }

        return json_decode($message, true);
    }

    public function close(): void
    {
        if ($this->socket) {
            $closeFrame = $this->encodeFrame('', 0x8);
            socket_write($this->socket, $closeFrame);
            socket_close($this->socket);
        }
        $this->connected = false;
    }

    private function encodeFrame(string $payload, int $opcode = 0x1): string
    {
        $length = strlen($payload);
        $frame = chr(0x80 | $opcode);

        if ($length <= 125) {
            $frame .= chr($length);
        } elseif ($length <= 65535) {
            $frame .= chr(126) . pack('n', $length);
        } else {
            $frame .= chr(127) . pack('J', $length);
        }

        $frame .= $payload;
        return $frame;
    }

    private function decodeFrame(): ?string
    {
        if (strlen($this->buffer) < 2) {
            return null;
        }

        $byte1 = ord($this->buffer[0]);
        $byte2 = ord($this->buffer[1]);
        
        $opcode = $byte1 & 0x0F;
        $masked = ($byte2 & 0x80) !== 0;
        $length = $byte2 & 0x7F;

        $offset = 2;

        if ($length === 126) {
            if (strlen($this->buffer) < 4) {
                return null;
            }
            $length = unpack('n', substr($this->buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($this->buffer) < 10) {
                return null;
            }
            $length = unpack('J', substr($this->buffer, 2, 8))[1];
            $offset = 10;
        }

        if ($masked) {
            if (strlen($this->buffer) < $offset + 4) {
                return null;
            }
            $offset += 4;
        }

        if (strlen($this->buffer) < $offset + $length) {
            return null;
        }

        $payload = substr($this->buffer, $offset, $length);
        $this->buffer = substr($this->buffer, $offset + $length);

        if ($opcode === 0x8) {
            $this->connected = false;
            return null;
        }

        return $payload;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }
}

echo "WebSocket Client Test\n";
echo "=====================\n\n";

$host = $argv[1] ?? '127.0.0.1';
$port = (int)($argv[2] ?? 9501);
$token = $argv[3] ?? null;

$client = new WebSocketClient($host, $port);

echo "Connecting to {$host}:{$port}...\n";

if ($client->connect('/', $token)) {
    echo "Connected successfully!\n\n";
    
    $client->send(['type' => 'ping', 'data' => 'hello']);
    echo "Sent: ping\n";
    
    sleep(1);
    
    $response = $client->receive(2);
    if ($response) {
        echo "Received: " . json_encode($response) . "\n";
    }
    
    $client->send(['type' => 'stats']);
    echo "\nSent: stats request\n";
    
    sleep(1);
    
    $response = $client->receive(2);
    if ($response) {
        echo "Stats: " . json_encode($response, JSON_PRETTY_PRINT) . "\n";
    }
    
    $client->send(['type' => 'join', 'group' => 'test-room']);
    echo "\nJoined group: test-room\n";
    
    sleep(1);
    
    $client->send(['type' => 'group_message', 'group' => 'test-room', 'message' => 'Hello everyone!']);
    echo "Sent group message\n";
    
    sleep(1);
    
    $response = $client->receive(2);
    if ($response) {
        echo "Response: " . json_encode($response) . "\n";
    }
    
    echo "\nClosing connection...\n";
    $client->close();
    echo "Done!\n";
} else {
    echo "Connection failed!\n";
    exit(1);
}
