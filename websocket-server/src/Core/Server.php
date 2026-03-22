<?php

declare(strict_types=1);

namespace WebSocketServer\Core;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Socket\SocketServer;
use React\Socket\ConnectionInterface;
use WebSocketServer\Connection\ConnectionManager;
use WebSocketServer\Message\MessageRouter;
use WebSocketServer\Auth\AuthManager;
use WebSocketServer\Security\SecurityManager;
use WebSocketServer\Monitor\Monitor;
use WebSocketServer\Redis\RedisManager;
use Psr\Log\LoggerInterface;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RotatingFileHandler;

/**
 * WebSocket服务器核心类
 * 
 * 负责WebSocket服务器的启动、运行和关闭
 * 采用异步非阻塞I/O模型，支持高并发连接处理
 * 
 * @package WebSocketServer\Core
 */
class Server
{
    /**
     * @var LoopInterface 事件循环
     */
    private LoopInterface $loop;

    /**
     * @var SocketServer|null Socket服务器
     */
    private ?SocketServer $socket = null;

    /**
     * @var ConnectionManager 连接管理器
     */
    private ConnectionManager $connectionManager;

    /**
     * @var MessageRouter 消息路由器
     */
    private MessageRouter $messageRouter;

    /**
     * @var AuthManager 认证管理器
     */
    private AuthManager $authManager;

    /**
     * @var SecurityManager 安全管理器
     */
    private SecurityManager $securityManager;

    /**
     * @var Monitor 监控器
     */
    private Monitor $monitor;

    /**
     * @var RedisManager Redis管理器
     */
    private RedisManager $redisManager;

    /**
     * @var LoggerInterface 日志记录器
     */
    private LoggerInterface $logger;

    /**
     * @var array 服务器配置
     */
    private array $config;

    /**
     * @var bool 服务器运行状态
     */
    private bool $running = false;

    /**
     * 构造函数
     * 
     * @param array $config 服务器配置
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge($this->getDefaultConfig(), $config);
        $this->loop = Loop::get();
        $this->initializeLogger();
        $this->initializeComponents();
    }

    /**
     * 获取默认配置
     * 
     * @return array 默认配置数组
     */
    private function getDefaultConfig(): array
    {
        return [
            'host' => $_ENV['WS_HOST'] ?? '0.0.0.0',
            'port' => (int)($_ENV['WS_PORT'] ?? 8080),
            'tls_enabled' => filter_var($_ENV['WS_TLS_ENABLED'] ?? false, FILTER_VALIDATE_BOOL),
            'tls_cert' => $_ENV['WS_TLS_CERT_PATH'] ?? '',
            'tls_key' => $_ENV['WS_TLS_KEY_PATH'] ?? '',
            'max_connections' => (int)($_ENV['MAX_TOTAL_CONNECTIONS'] ?? 10000),
            'max_connections_per_ip' => (int)($_ENV['MAX_CONNECTIONS_PER_IP'] ?? 10),
            'heartbeat_interval' => (int)($_ENV['HEARTBEAT_INTERVAL'] ?? 30),
            'heartbeat_timeout' => (int)($_ENV['HEARTBEAT_TIMEOUT'] ?? 300),
        ];
    }

    /**
     * 初始化日志记录器
     * 
     * @return void
     */
    private function initializeLogger(): void
    {
        $logLevel = match ($_ENV['LOG_LEVEL'] ?? 'info') {
            'debug' => Logger::DEBUG,
            'info' => Logger::INFO,
            'warning' => Logger::WARNING,
            'error' => Logger::ERROR,
            default => Logger::INFO,
        };

        $logPath = $_ENV['LOG_PATH'] ?? 'logs/websocket.log';
        $logDir = dirname($logPath);
        
        // 确保日志目录存在
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        $this->logger = new Logger('websocket');
        $this->logger->pushHandler(new RotatingFileHandler($logPath, 30, $logLevel));
        $this->logger->pushHandler(new StreamHandler('php://stdout', $logLevel));
    }

    /**
     * 初始化各组件
     * 
     * @return void
     */
    private function initializeComponents(): void
    {
        // 初始化Redis管理器
        $this->redisManager = new RedisManager($this->logger);

        // 初始化连接管理器
        $this->connectionManager = new ConnectionManager(
            $this->config['max_connections'],
            $this->config['max_connections_per_ip'],
            $this->logger
        );

        // 初始化认证管理器
        $this->authManager = new AuthManager($this->logger);

        // 初始化安全管理器
        $this->securityManager = new SecurityManager($this->logger);

        // 初始化消息路由器
        $this->messageRouter = new MessageRouter(
            $this->connectionManager,
            $this->authManager,
            $this->redisManager,
            $this->logger
        );

        // 初始化监控器
        $this->monitor = new Monitor($this->connectionManager, $this->logger);
    }

    /**
     * 启动WebSocket服务器
     * 
     * @return void
     * @throws \Exception 启动失败时抛出异常
     */
    public function start(): void
    {
        if ($this->running) {
            throw new \RuntimeException('服务器已经在运行中');
        }

        $address = sprintf('%s:%d', $this->config['host'], $this->config['port']);
        
        // 配置TLS上下文
        $context = [];
        if ($this->config['tls_enabled']) {
            if (empty($this->config['tls_cert']) || empty($this->config['tls_key'])) {
                throw new \RuntimeException('启用TLS时必须提供证书和密钥路径');
            }
            
            $context['tls'] = [
                'local_cert' => $this->config['tls_cert'],
                'local_pk' => $this->config['tls_key'],
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_SERVER |
                    STREAM_CRYPTO_METHOD_TLSv1_2_SERVER,
            ];
            
            $address = 'tls://' . $address;
            $this->logger->info('TLS已启用');
        }

        $this->socket = new SocketServer($address, $context, $this->loop);
        
        $this->socket->on('connection', function (ConnectionInterface $connection) {
            $this->handleConnection($connection);
        });

        $this->running = true;
        $this->logger->info('WebSocket服务器启动成功', [
            'address' => $address,
            'tls' => $this->config['tls_enabled'],
        ]);

        // 启动定时任务
        $this->startPeriodicTasks();

        // 运行事件循环
        $this->loop->run();
    }

    /**
     * 处理新连接
     * 
     * @param ConnectionInterface $connection 新连接
     * @return void
     */
    private function handleConnection(ConnectionInterface $connection): void
    {
        $clientInfo = $connection->getRemoteAddress();
        
        // 安全检查
        if (!$this->securityManager->allowConnection($clientInfo)) {
            $this->logger->warning('连接被安全策略拒绝', ['client' => $clientInfo]);
            $connection->close();
            return;
        }

        // 检查连接数限制
        if (!$this->connectionManager->canAcceptConnection($clientInfo)) {
            $this->logger->warning('连接数达到上限', ['client' => $clientInfo]);
            $connection->close();
            return;
        }

        // 注册连接
        $connectionId = $this->connectionManager->registerConnection($connection);
        $this->logger->info('新连接建立', ['connection_id' => $connectionId]);

        // 处理数据接收
        $buffer = '';
        $connection->on('data', function ($data) use ($connection, $connectionId, &$buffer) {
            $buffer .= $data;
            
            // 检查消息大小限制
            if (strlen($buffer) > (int)($_ENV['MAX_MESSAGE_SIZE'] ?? 1048576)) {
                $this->logger->warning('消息大小超过限制', ['connection_id' => $connectionId]);
                $this->connectionManager->closeConnection($connectionId, 1009, '消息过大');
                return;
            }

            // 处理WebSocket握手
            if (!$this->connectionManager->isHandshakeComplete($connectionId)) {
                if ($this->processHandshake($connectionId, $buffer)) {
                    $buffer = '';
                }
                return;
            }

            // 处理WebSocket帧
            while (($frame = $this->parseFrame($buffer)) !== null) {
                $buffer = substr($buffer, $frame['length']);
                $this->handleFrame($connectionId, $frame);
            }
        });

        // 处理连接关闭
        $connection->on('close', function () use ($connectionId) {
            $this->logger->info('连接关闭', ['connection_id' => $connectionId]);
            $this->connectionManager->removeConnection($connectionId);
        });

        // 处理错误
        $connection->on('error', function (\Exception $e) use ($connectionId) {
            $this->logger->error('连接错误', [
                'connection_id' => $connectionId,
                'error' => $e->getMessage(),
            ]);
        });
    }

    /**
     * 处理WebSocket握手
     * 
     * @param string $connectionId 连接ID
     * @param string $data 接收到的数据
     * @return bool 握手是否成功
     */
    private function processHandshake(string $connectionId, string $data): bool
    {
        // 解析HTTP请求
        if (!str_contains($data, "\r\n\r\n")) {
            return false; // 数据不完整，等待更多数据
        }

        $headers = $this->parseHttpHeaders($data);
        
        // 验证WebSocket升级请求
        if (!isset($headers['upgrade']) || strtolower($headers['upgrade']) !== 'websocket') {
            $this->logger->warning('无效的WebSocket升级请求', ['connection_id' => $connectionId]);
            $this->connectionManager->closeConnection($connectionId);
            return false;
        }

        // 验证Sec-WebSocket-Key
        if (!isset($headers['sec-websocket-key'])) {
            $this->logger->warning('缺少Sec-WebSocket-Key', ['connection_id' => $connectionId]);
            $this->connectionManager->closeConnection($connectionId);
            return false;
        }

        // 生成响应密钥
        $acceptKey = base64_encode(sha1(
            $headers['sec-websocket-key'] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11',
            true
        ));

        // 构建握手响应
        $response = "HTTP/1.1 101 Switching Protocols\r\n";
        $response .= "Upgrade: websocket\r\n";
        $response .= "Connection: Upgrade\r\n";
        $response .= "Sec-WebSocket-Accept: {$acceptKey}\r\n";
        $response .= "\r\n";

        // 发送握手响应
        $this->connectionManager->sendRaw($connectionId, $response);
        $this->connectionManager->completeHandshake($connectionId, $headers);

        $this->logger->info('WebSocket握手成功', ['connection_id' => $connectionId]);
        return true;
    }

    /**
     * 解析HTTP头
     * 
     * @param string $data HTTP请求数据
     * @return array 解析后的头部数组
     */
    private function parseHttpHeaders(string $data): array
    {
        $headers = [];
        $lines = explode("\r\n", $data);
        
        foreach ($lines as $line) {
            if (empty($line)) {
                break;
            }
            
            if (str_contains($line, ':')) {
                list($key, $value) = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
        }

        return $headers;
    }

    /**
     * 解析WebSocket帧
     * 
     * @param string $data 数据缓冲区
     * @return array|null 解析后的帧数据，数据不足时返回null
     */
    private function parseFrame(string &$data): ?array
    {
        $length = strlen($data);
        
        if ($length < 2) {
            return null;
        }

        $byte1 = ord($data[0]);
        $byte2 = ord($data[1]);

        $fin = ($byte1 >> 7) & 1;
        $rsv = ($byte1 >> 4) & 7;
        $opcode = $byte1 & 15;
        $masked = ($byte2 >> 7) & 1;
        $payloadLen = $byte2 & 127;

        $offset = 2;

        // 解析扩展长度
        if ($payloadLen === 126) {
            if ($length < $offset + 2) {
                return null;
            }
            $payloadLen = unpack('n', substr($data, $offset, 2))[1];
            $offset += 2;
        } elseif ($payloadLen === 127) {
            if ($length < $offset + 8) {
                return null;
            }
            $payloadLen = unpack('J', substr($data, $offset, 8))[1];
            $offset += 8;
        }

        // 解析掩码
        $mask = null;
        if ($masked) {
            if ($length < $offset + 4) {
                return null;
            }
            $mask = substr($data, $offset, 4);
            $offset += 4;
        }

        // 检查数据是否完整
        if ($length < $offset + $payloadLen) {
            return null;
        }

        // 提取载荷数据
        $payload = substr($data, $offset, $payloadLen);

        // 解码掩码数据
        if ($masked && $mask) {
            $decoded = '';
            for ($i = 0; $i < $payloadLen; $i++) {
                $decoded .= $payload[$i] ^ $mask[$i % 4];
            }
            $payload = $decoded;
        }

        return [
            'fin' => $fin,
            'rsv' => $rsv,
            'opcode' => $opcode,
            'masked' => $masked,
            'length' => $offset + $payloadLen,
            'payload' => $payload,
        ];
    }

    /**
     * 处理WebSocket帧
     * 
     * @param string $connectionId 连接ID
     * @param array $frame 帧数据
     * @return void
     */
    private function handleFrame(string $connectionId, array $frame): void
    {
        $opcode = $frame['opcode'];

        switch ($opcode) {
            case 0x1: // 文本帧
            case 0x2: // 二进制帧
                $this->handleMessage($connectionId, $frame['payload']);
                break;

            case 0x8: // 关闭帧
                $this->connectionManager->closeConnection($connectionId);
                break;

            case 0x9: // Ping帧
                $this->connectionManager->sendPong($connectionId);
                break;

            case 0xA: // Pong帧
                $this->connectionManager->updateHeartbeat($connectionId);
                break;

            default:
                $this->logger->warning('未知的操作码', [
                    'connection_id' => $connectionId,
                    'opcode' => $opcode,
                ]);
        }
    }

    /**
     * 处理消息
     * 
     * @param string $connectionId 连接ID
     * @param string $payload 消息内容
     * @return void
     */
    private function handleMessage(string $connectionId, string $payload): void
    {
        // 频率限制检查
        if (!$this->securityManager->allowMessage($connectionId)) {
            $this->logger->warning('消息频率超过限制', ['connection_id' => $connectionId]);
            return;
        }

        // 路由消息
        $this->messageRouter->route($connectionId, $payload);
    }

    /**
     * 启动定时任务
     * 
     * @return void
     */
    private function startPeriodicTasks(): void
    {
        // 心跳检测
        $heartbeatInterval = $this->config['heartbeat_interval'];
        $this->loop->addPeriodicTimer($heartbeatInterval, function () {
            $this->connectionManager->checkHeartbeats($this->config['heartbeat_timeout']);
        });

        // 监控数据收集
        if (filter_var($_ENV['METRICS_ENABLED'] ?? true, FILTER_VALIDATE_BOOL)) {
            $metricsInterval = (int)($_ENV['METRICS_INTERVAL'] ?? 60);
            $this->loop->addPeriodicTimer($metricsInterval, function () {
                $this->monitor->collectMetrics();
            });
        }
    }

    /**
     * 停止服务器
     * 
     * @return void
     */
    public function stop(): void
    {
        if (!$this->running) {
            return;
        }

        $this->logger->info('正在停止WebSocket服务器...');

        // 关闭所有连接
        $this->connectionManager->closeAllConnections();

        // 关闭Socket服务器
        if ($this->socket) {
            $this->socket->close();
        }

        $this->running = false;
        $this->logger->info('WebSocket服务器已停止');
    }

    /**
     * 获取服务器状态
     * 
     * @return array 服务器状态信息
     */
    public function getStatus(): array
    {
        return [
            'running' => $this->running,
            'connections' => $this->connectionManager->getConnectionCount(),
            'config' => $this->config,
        ];
    }
}
