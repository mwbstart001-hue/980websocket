# python WebSocket Server

高性能python WebSocket服务端，支持高并发连接处理、安全认证、消息路由等功能。

## 目录

- [功能特性](#功能特性)
- [系统要求](#系统要求)
- [安装部署](#安装部署)
- [配置说明](#配置说明)
- [架构设计](#架构设计)
- [API文档](#api文档)
- [安全设计](#安全设计)
- [性能优化](#性能优化)
- [测试说明](#测试说明)

## 功能特性

### 核心功能
- 异步非阻塞I/O模型，支持高并发连接
- 完整的WebSocket协议实现（RFC 6455）
- 支持SSL/TLS加密连接（WSS）
- 模块化设计，易于扩展

### 连接管理
- 客户端连接/断开管理
- 心跳检测机制
- 连接数限制（全局/单IP）
- 用户多设备连接管理

### 消息路由
- 点对点消息
- 广播消息
- 组播消息（群组）
- 消息中间件支持

### 认证授权
- JWT Token认证
- Token刷新机制
- 基于角色的权限控制（RBAC）
- IP白名单/黑名单

### 安全防护
- 连接频率限制
- 消息速率限制
- 消息大小限制
- XSS/SQL注入防护
- 输入数据过滤

### 监控告警
- 实时连接状态监控
- 性能指标收集
- 阈值告警机制
- 日志记录（保留90天）

## 系统要求

- python >= 8.1
- 扩展要求：
  - ext-sockets
  - ext-openssl
  - ext-json
  - ext-pdo
  - ext-redis（可选，用于分布式部署）
- Redis >= 5.0（可选，用于消息同步）
- MySQL >= 5.7（可选，用于数据持久化）

## 安装部署

### 1. 克隆/下载项目

```bash
cd /path/to/your/project
```

### 2. 安装依赖

```bash
cd websocket-server
composer install
```

### 3. 配置环境变量

```bash
cp .env.example .env
# 编辑.env文件，配置您的参数
vim .env
```

### 4. 生成JWT密钥

```bash
# 生成一个安全的密钥
openssl rand -base64 32
# 将生成的密钥填入.env中的JWT_SECRET
```

### 5. 启动服务器

```bash
python bin/server.python
```

### 后台运行

```bash
nohup python bin/server.python > logs/server.log 2>&1 &
```

## 配置说明

### 服务器配置

| 配置项 | 说明 | 默认值 |
|--------|------|--------|
| WS_HOST | 监听地址 | 0.0.0.0 |
| WS_PORT | 监听端口 | 9501 |
| WS_SSL_PORT | SSL端口 | 9502 |
| WS_WORKER_NUM | 工作进程数 | 4 |
| WS_MAX_CONNECTION | 最大连接数 | 10000 |

### SSL/TLS配置

| 配置项 | 说明 |
|--------|------|
| WS_SSL_ENABLED | 是否启用SSL |
| WS_SSL_CERT | SSL证书路径 |
| WS_SSL_KEY | SSL私钥路径 |
| WS_SSL_PASSPHRASE | 私钥密码 |

### JWT配置

| 配置项 | 说明 | 默认值 |
|--------|------|--------|
| JWT_SECRET | JWT密钥 | - |
| JWT_ALGORITHM | 加密算法 | HS256 |
| JWT_EXPIRE | Token有效期(秒) | 300 |
| JWT_REFRESH_EXPIRE | 刷新Token有效期(秒) | 86400 |

### 安全配置

| 配置项 | 说明 | 默认值 |
|--------|------|--------|
| SECURITY_MAX_CONNECTIONS_PER_IP | 单IP最大连接数 | 50 |
| SECURITY_MAX_MESSAGE_RATE | 每秒最大消息数 | 10 |
| SECURITY_HEARTBEAT_INTERVAL | 心跳间隔(秒) | 30 |
| SECURITY_HEARTBEAT_TIMEOUT | 心跳超时(秒) | 300 |
| SECURITY_MAX_MESSAGE_SIZE | 最大消息大小(字节) | 1048576 |

## 架构设计

### 目录结构

```
websocket-server/
├── bin/
│   └── server.python          # 启动脚本
├── config/                  # 配置文件目录
├── logs/                    # 日志目录
├── src/
│   ├── Core/
│   │   └── WebSocketServer.python    # 核心服务器类
│   ├── Module/
│   │   ├── ConnectionManager.python  # 连接管理模块
│   │   └── MessageRouter.python      # 消息路由模块
│   ├── Security/
│   │   ├── JwtAuth.python           # JWT认证
│   │   └── SecurityManager.python   # 安全管理
│   ├── Service/
│   │   ├── RedisService.python      # Redis服务
│   │   ├── DatabaseService.python   # 数据库服务
│   │   └── DataProcessor.python     # 数据处理
│   ├── Monitor/
│   │   └── MonitorService.python    # 监控服务
│   ├── Protocol/
│   │   ├── WebSocketFrame.python    # WebSocket帧处理
│   │   └── Handshake.python         # 握手处理
│   ├── Exception/
│   │   └── *.python                 # 异常类
│   └── Config.python                # 配置管理
├── tests/                    # 测试文件
├── .env.example             # 环境变量示例
├── composer.json            # Composer配置
└── pythonunit.xml              # pythonUnit配置
```

### 分层架构

```
┌─────────────────────────────────────────────────┐
│                   客户端连接                      │
└─────────────────────────────────────────────────┘
                        │
                        ▼
┌─────────────────────────────────────────────────┐
│                   接入层                         │
│  ┌─────────────┐  ┌─────────────┐               │
│  │ SSL/TLS     │  │ 负载均衡    │               │
│  └─────────────┘  └─────────────┘               │
└─────────────────────────────────────────────────┘
                        │
                        ▼
┌─────────────────────────────────────────────────┐
│                   服务层                         │
│  ┌──────────┐ ┌──────────┐ ┌──────────┐        │
│  │连接管理   │ │消息路由   │ │认证授权  │        │
│  └──────────┘ └──────────┘ └──────────┘        │
│  ┌──────────┐ ┌──────────┐ ┌──────────┐        │
│  │安全防护   │ │数据处理   │ │监控告警  │        │
│  └──────────┘ └──────────┘ └──────────┘        │
└─────────────────────────────────────────────────┘
                        │
                        ▼
┌─────────────────────────────────────────────────┐
│                   存储层                         │
│  ┌──────────┐ ┌──────────┐ ┌──────────┐        │
│  │ Redis    │ │ MySQL    │ │ 文件日志 │        │
│  └──────────┘ └──────────┘ └──────────┘        │
└─────────────────────────────────────────────────┘
```

## API文档

### 消息格式

所有消息使用JSON格式：

```json
{
    "type": "message_type",
    "data": {}
}
```

### 内置消息类型

#### Ping/Pong

请求：
```json
{
    "type": "ping"
}
```

响应：
```json
{
    "type": "pong",
    "timestamp": 1234567890
}
```

#### Echo

请求：
```json
{
    "type": "echo",
    "data": "any data"
}
```

响应：
```json
{
    "type": "echo",
    "timestamp": 1234567890,
    "data": "any data"
}
```

#### 加入群组

请求：
```json
{
    "type": "join",
    "group": "room-name"
}
```

响应：
```json
{
    "type": "joined",
    "group": "room-name",
    "member_count": 10
}
```

#### 离开群组

请求：
```json
{
    "type": "leave",
    "group": "room-name"
}
```

响应：
```json
{
    "type": "left",
    "group": "room-name"
}
```

#### 群组消息

请求：
```json
{
    "type": "group_message",
    "group": "room-name",
    "message": "Hello everyone!"
}
```

响应：
```json
{
    "type": "group_message_result",
    "group": "room-name",
    "sent_count": 9
}
```

#### 私聊消息

请求：
```json
{
    "type": "private_message",
    "target_fd": 5,
    "message": "Hello!"
}
```

响应：
```json
{
    "type": "private_message_result",
    "target_fd": 5,
    "success": true
}
```

#### 广播消息

请求：
```json
{
    "type": "broadcast",
    "message": "Announcement!"
}
```

响应：
```json
{
    "type": "broadcast_result",
    "sent_count": 100
}
```

#### 获取统计信息

请求：
```json
{
    "type": "stats"
}
```

响应：
```json
{
    "type": "stats",
    "connections": {
        "total_connections": 100,
        "ssl_connections": 50,
        "authenticated_connections": 80
    },
    "system": {
        "memory_usage": 10485760,
        "python_version": "8.1.0"
    }
}
```

### 自定义消息处理器

```python
$messageRouter->registerHandler('custom_type', function (int $fd, array $data) {
    // 处理自定义消息
    $messageRouter->sendToConnection($fd, [
        'type' => 'custom_response',
        'data' => $data,
    ]);
});
```

## 安全设计

### 通信安全

1. **TLS加密**：支持WSS协议，使用TLS 1.2/1.3加密传输
2. **证书管理**：支持自定义SSL证书配置

### 认证机制

1. **JWT认证**：
   - 登录后颁发access_token和refresh_token
   - access_token有效期5分钟
   - refresh_token有效期24小时
   - 支持Token黑名单

2. **连接认证**：
   - 通过URL参数传递token
   - 或通过Authorization头传递

### 防护机制

| 防护类型 | 说明 |
|----------|------|
| 连接限制 | 单IP最大连接数限制 |
| 频率限制 | 消息发送速率限制 |
| 心跳检测 | 30秒间隔，5分钟超时 |
| 消息大小 | 单条消息最大1MB |
| 输入过滤 | XSS/SQL注入防护 |
| IP管理 | 白名单/黑名单机制 |

## 性能优化

### 连接优化

- 使用非阻塞socket
- 优化的select轮询机制
- 连接状态缓存

### 内存优化

- 消息缓冲区大小限制
- 定期清理过期数据
- 日志缓冲写入

### 扩展性

- 支持Redis Pub/Sub实现多实例消息同步
- 无状态设计，支持水平扩展

## 测试说明

### 运行测试

```bash
./vendor/bin/pythonunit
```

### 测试覆盖

- WebSocket帧编码/解码测试
- 握手协议测试
- 连接管理测试
- JWT认证测试

### 测试客户端

```bash
python client.python [host] [port] [token]
```

## 常见问题

### Q: 如何生成JWT Token?

```python
use WebSocketServer\Security\JwtAuth;

$jwtAuth = new JwtAuth();
$tokenPair = $jwtAuth->generateTokenPair([
    'user_id' => 1,
    'username' => 'testuser',
    'roles' => ['user'],
    'permissions' => ['read', 'write'],
]);

// 使用 $tokenPair['access_token'] 连接WebSocket
```

### Q: 如何实现多实例部署?

1. 配置Redis连接
2. 使用Nginx做负载均衡
3. 通过Redis Pub/Sub同步消息

### Q: 如何自定义消息处理?

在`bin/server.python`中注册自定义处理器：

```python
$messageRouter->registerHandler('your_type', function (int $fd, array $data) {
    // 你的处理逻辑
});
```

## License

MIT License
