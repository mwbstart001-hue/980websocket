# python WebSocket 服务端

一个功能完整的python WebSocket服务端实现，采用异步非阻塞I/O模型，支持高并发连接处理。

## 架构设计

### 核心架构
- **异步非阻塞I/O模型**: 基于Reactpython和Ratchet实现
- **模块化设计**: 连接管理、消息处理、认证授权、数据持久化等独立模块
- **分层架构**: 接入层 → 服务层 → 存储层
- **水平扩展**: 通过Redis Pub/Sub实现多实例间的消息同步

### 功能模块

| 模块 | 功能说明 |
|------|----------|
| **连接管理模块** | 客户端连接/断开、心跳检测、连接数限制、IP封禁 |
| **消息路由模块** | 点对点、广播、组播、用户多设备消息 |
| **认证授权模块** | JWT Token验证、权限控制、会话管理、Token刷新 |
| **数据处理模块** | 消息序列化、协议解析、数据校验、签名验证 |
| **监控告警模块** | 连接状态监控、性能指标收集、异常日志记录 |
| **集群同步模块** | Redis Pub/Sub多实例消息同步 |

## 安全特性

### 通信安全
- 支持WSS(WebSocket Secure)协议，TLS 1.3加密传输
- 消息内容加密：AES-256-GCM对称加密
- 消息签名验证：HMAC-SHA256防篡改

### 认证与授权
- JWT Token机制：含用户ID、角色权限和过期时间
- Token自动刷新机制
- IP白名单和设备指纹验证
- 基于角色的访问控制(RBAC)

### 防护机制
- 单IP最大连接数限制（默认100）
- 总连接数上限（默认10000）
- 消息发送速率限制（默认10条/秒）
- 消息大小限制：单条消息不超过1MB
- 心跳检测：5分钟无响应自动断开
- 连接频率限制：单IP每分钟最多100次连接

## 项目结构

```
websocket-server/
├── src/
│   ├── Config/
│   │   └── Config.python              # 配置文件
│   ├── Logger/
│   │   └── Logger.python              # 日志管理
│   ├── Auth/
│   │   └── AuthManager.python         # 认证授权
│   ├── Connection/
│   │   ├── Connection.python          # 连接封装
│   │   └── ConnectionManager.python   # 连接管理
│   ├── Message/
│   │   ├── Message.python             # 消息结构
│   │   └── MessageRouter.python       # 消息路由
│   ├── Cluster/
│   │   └── RedisCluster.python        # Redis集群同步
│   └── Server/
│       └── WebSocketServer.python     # 核心服务处理器
├── vendor/                         # Composer依赖
├── logs/                           # 日志目录
├── server.python                      # 服务启动文件
├── test_client.html               # Web测试客户端
├── generate_token.python             # JWT Token生成工具
├── composer.json                  # Composer配置
└── README.md                      # 本文档
```

## 安装与运行

### 环境要求
- python 7.4+ 或 python 8.x
- Composer
- Redis（可选，用于集群模式）

### 安装依赖
```bash
composer install
```

### 配置
编辑 `src/Config/Config.python` 修改配置：

```python
// 服务器配置
public const SERVER_HOST = '0.0.0.0';
public const SERVER_PORT = 8080;

// JWT配置（生产环境必须修改！）
public const JWT_SECRET = 'your-256-bit-secret-key-here-keep-it-safe';

// Redis配置（用于集群模式）
public const REDIS_HOST = '127.0.0.1';
public const REDIS_PORT = 6379;
```

### 启动服务
```bash
python server.python
```

成功启动后输出：
```
========================================
python WebSocket Server Starting...
========================================
Server: 0.0.0.0:8080
WebSocket Path: /ws
TLS Enabled: No
Max Connections: 10000
TLS Configuration: Disabled (ws://)
Redis Cluster: Connected
Instance ID: ws_hostname_abc123
========================================
Server started successfully!
WebSocket URL: ws://0.0.0.0:8080/ws
========================================
```

## 使用说明

### 测试客户端
打开 `test_client.html` 在浏览器中进行测试。

### 生成测试Token
```bash
# 生成普通用户Token
python generate_token.python user123 user

# 生成管理员Token
python generate_token.python admin123 admin

# 生成带自定义权限的Token
python generate_token.python user456 user "chat,send_message"
```

### 消息格式

#### 基础消息结构
```json
{
    "id": "msg_abc123",
    "type": "text",
    "target_type": "single",
    "target_id": "conn_xyz789",
    "sender_id": "user123",
    "content": "Hello World!",
    "timestamp": 1704067200,
    "signature": "sha256_hash",
    "metadata": {}
}
```

#### 消息类型
- `text`: 普通文本消息
- `binary`: 二进制消息
- `heartbeat`: 心跳消息
- `ack`: 确认消息
- `error`: 错误消息
- `system`: 系统消息
- `command`: 命令消息

#### 目标类型
- `single`: 点对点（连接ID）
- `broadcast`: 广播（所有连接）
- `group`: 组播（组名）
- `user`: 用户设备（用户ID）

### 可用命令

发送 `command` 类型消息执行操作：

#### 1. 订阅组
```json
{
    "type": "command",
    "content": {
        "action": "subscribe",
        "group": "chat_room"
    }
}
```

#### 2. 取消订阅
```json
{
    "type": "command",
    "content": {
        "action": "unsubscribe",
        "group": "chat_room"
    }
}
```

#### 3. 获取统计信息
```json
{
    "type": "command",
    "content": {
        "action": "get_stats"
    }
}
```

#### 4. 刷新Token
```json
{
    "type": "command",
    "content": {
        "action": "refresh_token",
        "token": "your_old_token"
    }
}
```

### 心跳机制
客户端每30秒发送心跳包：
```json
{
    "type": "heartbeat",
    "content": "ping"
}
```

## 集群部署

### 配置Nginx负载均衡
```nginx
upstream websocket {
    server ws1.example.com:8080;
    server ws2.example.com:8080;
    server ws3.example.com:8080;
}

server {
    listen 80;
    server_name ws.example.com;
    
    location /ws {
        proxy_pass http://websocket;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        
        # 超时设置
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
    }
}
```

### Redis配置
确保所有实例连接到同一个Redis服务器，配置 `Config.python`：
```python
public const REDIS_HOST = 'your_redis_server';
public const REDIS_PORT = 6379;
public const REDIS_PASSWORD = 'your_redis_password';
```

## 安全建议

1. **修改JWT密钥**: 生产环境必须修改 `JWT_SECRET` 为强随机字符串
2. **启用TLS**: 配置SSL证书启用WSS协议
3. **使用Redis密码**: 生产环境Redis必须设置密码
4. **配置防火墙**: 限制WebSocket端口访问范围
5. **定期轮换密钥**: JWT密钥和加密密钥定期更换
6. **监控日志**: 定期检查日志，及时发现异常行为

## 日志说明

日志文件位于 `logs/websocket.log`，包含以下信息：

- 连接事件：客户端连接/断开
- 消息事件：消息发送/接收
- 认证事件：成功/失败
- 安全事件：攻击检测、封禁记录
- 错误事件：异常和错误

日志格式：
```
[2024-01-01 12:00:00] websocket.INFO: Client connected {"connection_id":"abc123","ip":"127.0.0.1","port":54321,"event":"connection"}
```

## 扩展开发

### 添加自定义消息处理
修改 `WebSocketServer.python` 的 `onMessage` 方法添加自定义逻辑。

### 添加新的命令类型
在 `handleCommand` 方法中添加新的命令处理分支。

### 集成数据库
在需要持久化的模块中添加数据库操作，建议使用ORM框架如Eloquent。

## 故障排除

### 连接失败
- 检查防火墙规则
- 确认端口未被占用
- 查看日志文件错误信息

### 认证失败
- 验证JWT Token格式是否正确
- 检查JWT_SECRET是否一致
- 确认Token未过期

### Redis连接失败
- 检查Redis服务是否运行
- 验证Redis配置信息
- 确认网络连接正常

## License
MIT
