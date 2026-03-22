<?php

declare(strict_types=1);

namespace WebSocketServer\Core;

use WebSocketServer\Config;
use WebSocketServer\Exception\WebSocketException;
use WebSocketServer\Module\ConnectionManager;
use WebSocketServer\Module\MessageRouter;
use WebSocketServer\Security\SecurityManager;
use WebSocketServer\Monitor\MonitorService;
use WebSocketServer\Protocol\{WebSocketFrame, Handshake};

class WebSocketServer
{
    private $masterSocket;
    private $sslSocket = null;
    private array $clients = [];
    private array $clientBuffers = [];
    private array $clientHandshakes = [];
    private Config $config;
    private ConnectionManager $connectionManager;
    private MessageRouter $messageRouter;
    private SecurityManager $securityManager;
    private MonitorService $monitorService;
    private bool $running = false;
    private int $maxConnections;
    private int $maxMessageSize;
    private int $heartbeatInterval;
    private int $heartbeatTimeout;
    private array $clientHeartbeats = [];
    private $sslContext = null;

    public function __construct()
    {
        $this->config = Config::getInstance();
        $this->maxConnections = $this->config->get('WS_MAX_CONNECTION', 10000);
        $this->maxMessageSize = $this->config->get('SECURITY_MAX_MESSAGE_SIZE', 1048576);
        $this->heartbeatInterval = $this->config->get('SECURITY_HEARTBEAT_INTERVAL', 30);
        $this->heartbeatTimeout = $this->config->get('SECURITY_HEARTBEAT_TIMEOUT', 300);
    }

    public function setConnectionManager(ConnectionManager $manager): self
    {
        $this->connectionManager = $manager;
        return $this;
    }

    public function setMessageRouter(MessageRouter $router): self
    {
        $this->messageRouter = $router;
        return $this;
    }

    public function setSecurityManager(SecurityManager $manager): self
    {
        $this->securityManager = $manager;
        return $this;
    }

    public function setMonitorService(MonitorService $service): self
    {
        $this->monitorService = $service;
        return $this;
    }

    public function start(): void
    {
        $this->initializeSockets();
        $this->running = true;
        $this->log('info', 'WebSocket Server started');
        
        if ($this->monitorService) {
            $this->monitorService->recordMetric('server.start', 1);
        }

        $lastHeartbeatCheck = time();

        while ($this->running) {
            $read = array_merge([$this->masterSocket], $this->clients);
            $write = [];
            $except = [];

            if ($this->sslSocket) {
                $read[] = $this->sslSocket;
            }

            $timeout = 1;
            $numChanged = @socket_select($read, $write, $except, $timeout);

            if ($numChanged === false) {
                if (socket_last_error() !== SOCKET_EINTR) {
                    $this->log('error', 'socket_select error: ' . socket_strerror(socket_last_error()));
                }
                continue;
            }

            if ($numChanged > 0) {
                foreach ($read as $socket) {
                    if ($socket === $this->masterSocket) {
                        $this->handleNewConnection($socket, false);
                    } elseif ($this->sslSocket && $socket === $this->sslSocket) {
                        $this->handleNewConnection($socket, true);
                    } else {
                        $this->handleClientData($socket);
                    }
                }
            }

            $currentTime = time();
            if ($currentTime - $lastHeartbeatCheck >= $this->heartbeatInterval) {
                $this->checkHeartbeats();
                $lastHeartbeatCheck = $currentTime;
            }
        }

        $this->shutdown();
    }

    private function initializeSockets(): void
    {
        $host = $this->config->get('WS_HOST', '0.0.0.0');
        $port = $this->config->get('WS_PORT', 9501);
        $sslEnabled = $this->config->get('WS_SSL_ENABLED', false);
        $sslPort = $this->config->get('WS_SSL_PORT', 9502);

        $this->masterSocket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($this->masterSocket === false) {
            throw new WebSocketException('Failed to create socket: ' . socket_strerror(socket_last_error()));
        }

        socket_set_option($this->masterSocket, SOL_SOCKET, SO_REUSEADDR, 1);
        socket_set_nonblock($this->masterSocket);

        if (!socket_bind($this->masterSocket, $host, $port)) {
            throw new WebSocketException("Failed to bind socket to {$host}:{$port}");
        }

        if (!socket_listen($this->masterSocket, SOMAXCONN)) {
            throw new WebSocketException('Failed to listen on socket');
        }

        $this->log('info', "WebSocket server listening on {$host}:{$port}");

        if ($sslEnabled) {
            $this->initializeSSL($host, $sslPort);
        }
    }

    private function initializeSSL(string $host, int $port): void
    {
        $certFile = $this->config->get('WS_SSL_CERT');
        $keyFile = $this->config->get('WS_SSL_KEY');
        $passphrase = $this->config->get('WS_SSL_PASSPHRASE', '');

        if (!$certFile || !$keyFile) {
            $this->log('warning', 'SSL enabled but certificate or key file not configured');
            return;
        }

        $this->sslContext = stream_context_create([
            'ssl' => [
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
                'passphrase' => $passphrase,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_SERVER | STREAM_CRYPTO_METHOD_TLSv1_2_SERVER,
            ]
        ]);

        $this->sslSocket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        socket_set_option($this->sslSocket, SOL_SOCKET, SO_REUSEADDR, 1);
        socket_set_nonblock($this->sslSocket);
        socket_bind($this->sslSocket, $host, $port);
        socket_listen($this->sslSocket, SOMAXCONN);

        $this->log('info', "SSL WebSocket server listening on {$host}:{$port}");
    }

    private function handleNewConnection($socket, bool $isSSL): void
    {
        $client = socket_accept($socket);
        if ($client === false) {
            return;
        }

        if (count($this->clients) >= $this->maxConnections) {
            $this->log('warning', 'Maximum connections reached, rejecting new connection');
            socket_close($client);
            return;
        }

        socket_set_nonblock($client);
        socket_getpeername($client, $ip, $port);

        if ($this->securityManager) {
            $securityCheck = $this->securityManager->checkConnection($ip);
            if (!$securityCheck['allowed']) {
                $this->log('warning', "Connection rejected from {$ip}: {$securityCheck['reason']}");
                socket_close($client);
                return;
            }
        }

        $fd = (int)$client;
        $this->clients[$fd] = $client;
        $this->clientBuffers[$fd] = '';
        $this->clientHandshakes[$fd] = false;
        $this->clientHeartbeats[$fd] = [
            'last_pong' => time(),
            'is_ssl' => $isSSL,
            'ip' => $ip,
            'port' => $port,
        ];

        if ($this->connectionManager) {
            $this->connectionManager->addConnection($fd, $ip, $port, $isSSL);
        }

        if ($this->monitorService) {
            $this->monitorService->recordMetric('connection.new', 1, ['ip' => $ip, 'ssl' => $isSSL]);
        }

        $this->log('info', "New connection from {$ip}:{$port} (fd: {$fd}, ssl: " . ($isSSL ? 'yes' : 'no') . ")");
    }

    private function handleClientData($socket): void
    {
        $fd = (int)$socket;
        $buffer = '';
        $bytes = @socket_recv($socket, $buffer, 8192, 0);

        if ($bytes === false || $bytes === 0) {
            $this->closeConnection($fd, 'Client disconnected');
            return;
        }

        $this->clientBuffers[$fd] .= $buffer;

        if (!$this->clientHandshakes[$fd]) {
            $this->handleHandshake($fd, $socket);
        } else {
            $this->handleWebSocketData($fd, $socket);
        }
    }

    private function handleHandshake(int $fd, $socket): void
    {
        $buffer = $this->clientBuffers[$fd];
        $handshakeEnd = strpos($buffer, "\r\n\r\n");

        if ($handshakeEnd === false) {
            return;
        }

        $request = substr($buffer, 0, $handshakeEnd + 4);
        $this->clientBuffers[$fd] = substr($buffer, $handshakeEnd + 4);

        try {
            $headers = Handshake::parseHeaders($request);

            if (!Handshake::validateHandshake($headers)) {
                $response = Handshake::createErrorResponse(400, 'Bad Request');
                socket_write($socket, $response);
                $this->closeConnection($fd, 'Invalid handshake');
                return;
            }

            $parsedUrl = Handshake::parseQueryString($headers['path'] ?? '/');
            $queryParams = $parsedUrl['query'];

            if ($this->securityManager) {
                $authResult = $this->securityManager->authenticate($queryParams, $headers);
                if (!$authResult['authenticated']) {
                    $response = Handshake::createErrorResponse(401, $authResult['message']);
                    socket_write($socket, $response);
                    $this->closeConnection($fd, 'Authentication failed');
                    return;
                }

                if ($this->connectionManager) {
                    $this->connectionManager->setConnectionAuth($fd, $authResult['user']);
                }
            }

            $response = Handshake::createResponse($headers['sec-websocket-key']);
            socket_write($socket, $response);

            $this->clientHandshakes[$fd] = true;

            if ($this->connectionManager) {
                $this->connectionManager->setHandshakeComplete($fd);
            }

            if ($this->monitorService) {
                $this->monitorService->recordMetric('handshake.complete', 1, ['fd' => $fd]);
            }

            $this->log('info', "Handshake completed for fd: {$fd}");
        } catch (\Exception $e) {
            $this->log('error', "Handshake error for fd {$fd}: " . $e->getMessage());
            $this->closeConnection($fd, 'Handshake error');
        }
    }

    private function handleWebSocketData(int $fd, $socket): void
    {
        $buffer = $this->clientBuffers[$fd];

        while (strlen($buffer) >= 2) {
            try {
                $frame = WebSocketFrame::decode($buffer);
            } catch (\InvalidArgumentException $e) {
                if (strlen($buffer) > $this->maxMessageSize) {
                    $this->closeConnection($fd, 'Message too large');
                    return;
                }
                break;
            }

            $frameSize = strlen($frame->encode());
            if ($frameSize > strlen($buffer)) {
                break;
            }

            $buffer = substr($buffer, $this->calculateFrameLength($buffer));
            $this->clientBuffers[$fd] = $buffer;

            $this->handleFrame($fd, $socket, $frame);
        }
    }

    private function calculateFrameLength(string $data): int
    {
        $byte2 = ord($data[1]);
        $payloadLen = $byte2 & 0x7F;
        $masked = ($byte2 & 0x80) !== 0;

        $offset = 2;
        if ($payloadLen === 126) {
            $offset = 4;
        } elseif ($payloadLen === 127) {
            $offset = 10;
        }

        if ($masked) {
            $offset += 4;
        }

        $totalLen = $offset + $payloadLen;
        if ($payloadLen === 126) {
            $totalLen = $offset + unpack('n', substr($data, 2, 2))[1];
        } elseif ($payloadLen === 127) {
            $totalLen = $offset + unpack('J', substr($data, 2, 8))[1];
        }

        return $totalLen;
    }

    private function handleFrame(int $fd, $socket, WebSocketFrame $frame): void
    {
        if ($frame->isPing()) {
            $pong = WebSocketFrame::createPongFrame($frame->getPayload());
            socket_write($socket, $pong->encode());
            $this->clientHeartbeats[$fd]['last_pong'] = time();
            return;
        }

        if ($frame->isPong()) {
            $this->clientHeartbeats[$fd]['last_pong'] = time();
            return;
        }

        if ($frame->isClose()) {
            $this->closeConnection($fd, 'Client closed connection');
            return;
        }

        if ($frame->isText() || $frame->isBinary()) {
            $this->clientHeartbeats[$fd]['last_pong'] = time();

            if ($this->securityManager) {
                $rateCheck = $this->securityManager->checkMessageRate($fd);
                if (!$rateCheck['allowed']) {
                    $this->sendMessage($fd, [
                        'type' => 'error',
                        'code' => 5003,
                        'message' => $rateCheck['message'],
                    ]);
                    return;
                }
            }

            if ($this->messageRouter) {
                try {
                    $this->messageRouter->route($fd, $frame->getPayload(), $frame->isBinary());
                } catch (\Exception $e) {
                    $this->log('error', "Message routing error for fd {$fd}: " . $e->getMessage());
                    $this->sendMessage($fd, [
                        'type' => 'error',
                        'code' => 5004,
                        'message' => 'Message routing failed',
                    ]);
                }
            }

            if ($this->monitorService) {
                $this->monitorService->recordMetric('message.received', 1, [
                    'fd' => $fd,
                    'type' => $frame->isText() ? 'text' : 'binary',
                    'size' => strlen($frame->getPayload()),
                ]);
            }
        }
    }

    private function checkHeartbeats(): void
    {
        $currentTime = time();
        $pingInterval = $this->heartbeatInterval;
        $timeout = $this->heartbeatTimeout;

        foreach ($this->clientHeartbeats as $fd => $heartbeat) {
            if (!isset($this->clients[$fd])) {
                continue;
            }

            $lastPong = $heartbeat['last_pong'];
            $elapsed = $currentTime - $lastPong;

            if ($elapsed >= $timeout) {
                $this->closeConnection($fd, 'Heartbeat timeout');
                continue;
            }

            if ($elapsed >= $pingInterval) {
                $ping = WebSocketFrame::createPingFrame();
                @socket_write($this->clients[$fd], $ping->encode());
            }
        }
    }

    public function sendMessage(int $fd, array|string $data): bool
    {
        if (!isset($this->clients[$fd]) || !$this->clientHandshakes[$fd]) {
            return false;
        }

        if (is_array($data)) {
            $data = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $frame = WebSocketFrame::createTextFrame($data);
        $result = @socket_write($this->clients[$fd], $frame->encode());

        if ($result === false) {
            $this->closeConnection($fd, 'Write failed');
            return false;
        }

        if ($this->monitorService) {
            $this->monitorService->recordMetric('message.sent', 1, ['fd' => $fd]);
        }

        return true;
    }

    public function broadcast(array|string $data, ?array $excludeFds = null): int
    {
        $sent = 0;
        foreach ($this->clients as $fd => $socket) {
            if ($excludeFds && in_array($fd, $excludeFds)) {
                continue;
            }
            if ($this->sendMessage($fd, $data)) {
                $sent++;
            }
        }
        return $sent;
    }

    public function broadcastToGroup(string $group, array|string $data, ?int $excludeFd = null): int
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
            if ($this->sendMessage($fd, $data)) {
                $sent++;
            }
        }

        return $sent;
    }

    private function closeConnection(int $fd, string $reason = ''): void
    {
        if (!isset($this->clients[$fd])) {
            return;
        }

        $socket = $this->clients[$fd];
        $clientInfo = $this->clientHeartbeats[$fd] ?? [];

        $closeFrame = WebSocketFrame::createCloseFrame(1000, $reason);
        @socket_write($socket, $closeFrame->encode());

        @socket_close($socket);

        unset($this->clients[$fd]);
        unset($this->clientBuffers[$fd]);
        unset($this->clientHandshakes[$fd]);
        unset($this->clientHeartbeats[$fd]);

        if ($this->connectionManager) {
            $this->connectionManager->removeConnection($fd);
        }

        if ($this->monitorService) {
            $this->monitorService->recordMetric('connection.closed', 1, [
                'fd' => $fd,
                'reason' => $reason,
                'ip' => $clientInfo['ip'] ?? 'unknown',
            ]);
        }

        $this->log('info', "Connection closed for fd: {$fd} (reason: {$reason})");
    }

    public function stop(): void
    {
        $this->running = false;
    }

    private function shutdown(): void
    {
        $this->log('info', 'Shutting down WebSocket server...');

        foreach ($this->clients as $fd => $socket) {
            $this->closeConnection($fd, 'Server shutdown');
        }

        if ($this->masterSocket) {
            socket_close($this->masterSocket);
        }

        if ($this->sslSocket) {
            socket_close($this->sslSocket);
        }

        if ($this->monitorService) {
            $this->monitorService->recordMetric('server.shutdown', 1);
        }

        $this->log('info', 'WebSocket server stopped');
    }

    public function getConnections(): array
    {
        return array_keys($this->clients);
    }

    public function getConnectionCount(): int
    {
        return count($this->clients);
    }

    public function getConnectionInfo(int $fd): ?array
    {
        return $this->clientHeartbeats[$fd] ?? null;
    }

    private function log(string $level, string $message): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[{$timestamp}] [{$level}] {$message}" . PHP_EOL;
        
        $logFile = $this->config->get('MONITOR_LOG_PATH', 'logs/server.log');
        $logPath = dirname(__DIR__, 2) . '/' . $logFile;
        
        if (!is_dir(dirname($logPath))) {
            mkdir(dirname($logPath), 0755, true);
        }
        
        file_put_contents($logPath, $logMessage, FILE_APPEND);
    }
}
