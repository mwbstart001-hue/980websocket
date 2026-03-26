# WebSocket Server - python 高性能WebSocket服务端

基于python构建的高性能、安全可靠的WebSocket服务器，支持高并发连接、多实例消息同步、JWT认证授权、完整的安全防护机制。

## 功能特性

### 核心功能
- **异步非阻塞I/O**：基于Reactpython，支持高并发连接处理
- **模块化设计**：连接管理、消息路由、认证授权、数据持久化等独立模块
- **分层架构**：接入层 → 服务层 → 存储层
- **水平扩展**：通过Redis Pub/Sub实现多实例间消息同步

### 消息模式
- **点对点消息**：用户间私密通信
- **广播消息**：全服广播
- **组播消息**：分组通信
- **频道订阅**：Redis频道订阅发布

### 认证授权
- **JWT Token认证**：支持访问Token和刷新Token
- **Token自动刷新**：防止会话劫持
- **权限控制**：基于角色的访问控制(RBAC)
- **设备指纹验证**：增强安全性

### 安全防护
- **TLS加密**：支持WSS协议，TLS 1.3加密传输
- **连接限制**：单IP连接数、总连接数、单用户连接数限制
- **频率控制**：消息发送速率限制、突发流量控制
- **心跳检测**：自动检测异常连接
- **消息大小限制**：防止内存溢出攻击
- **IP黑名单**：自动识别恶意IP
- **XSS防护**：输入过滤和输出编码

### 监控告警
- **实时监控**：连接数、消息吞吐量、错误率
- **性能指标**：内存使用、CPU负载
- **告警机制**：多级别告警规则
- **统计报表**：历史数据分析

## 系统要求

- python >= 8.1
- Redis >= 5.0（可选，用于多实例同步）
- OpenSSL（用于TLS加密）
- PCNTL扩展（用于信号处理）

## 安装

### 1. 克隆项目

```bash
cd websocket-server
```

### 2. 安装依赖

```bash
composer install
```

### 3. 配置环境变量

```bash
cp .env.example .env
# 编辑 .env 文件，配置您的参数
```

### 4. 生成TLS证书（生产环境必需）

```bash
# 开发环境可以使用自签名证书
openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
    -keyout config/ssl/server.key \
    -out config/ssl/server.crt
```

## 配置说明

### 基础配置 (.env)

```env
# WebSocket服务器配置
WS_HOST=0.0.0.0
WS_PORT=8080

# TLS/SSL配置
WS_TLS_ENABLED=true
WS_TLS_CERT_PATH=/path/to/cert.pem
WS_TLS_KEY_PATH=/path/to/key.pem

# JWT配置
JWT_SECRET_KEY=your-super-secret-key
JWT_ALGORITHM=HS256
JWT_EXPIRE_MINUTES=5

# Redis配置
REDIS_HOST=127.0.0.1
REDIS_PORT=6379

# 连接限制
MAX_CONNECTIONS_PER_IP=10
MAX_TOTAL_CONNECTIONS=10000
MAX_CONNECTIONS_PER_USER=10

# 消息速率限制
MAX_MESSAGES_PER_SECOND=10
MESSAGE_BURST_LIMIT=20

# 心跳检测
HEARTBEAT_INTERVAL=30
HEARTBEAT_TIMEOUT=300
```

## 使用说明

### 启动服务器

```bash
# 基本启动
python bin/server.python

# 指定端口
python bin/server.python -p 9000

# 守护进程模式
python bin/server.python -d

# 指定配置文件
python bin/server.python -c /path/to/.env

# 显示帮助
python bin/server.python --help
```

### 客户端连接示例

```javascript
// 创建WebSocket连接
const ws = new WebSocket('wss://localhost:8080');

// 连接建立
ws.onopen = function() {
    console.log('连接已建立');
    
    // 发送认证消息
    ws.send(JSON.stringify({
        type: 'auth',
        token: 'your-jwt-token'
    }));
};

// 接收消息
ws.onmessage = function(event) {
    const message = JSON.parse(event.data);
    console.log('收到消息:', message);
};

// 发送点对点消息
ws.send(JSON.stringify({
    type: 'message',
    target_user_id: 'user456',
    content: 'Hello!'
}));

// 发送广播消息
ws.send(JSON.stringify({
    type: 'broadcast',
    content: '大家好!'
}));

// 加入组
ws.send(JSON.stringify({
    type: 'join_group',
    group_id: 'room1'
}));

// 发送组消息
ws.send(JSON.stringify({
    type: 'group_message',
    group_id: 'room1',
    content: '组内消息'
}));

// 心跳保活
setInterval(() => {
    ws.send(JSON.stringify({ type: 'ping' }));
}, 30000);
```

### HTTP管理接口

```bash
# 获取服务器状态
curl http://localhost:8081/status

# 获取统计信息
curl http://localhost:8081/stats

# 获取健康检查
curl http://localhost:8081/health

# 获取性能指标
curl http://localhost:8081/metrics

# 广播消息
curl -X POST http://localhost:8081/broadcast \
    -H "Content-Type: application/json" \
    -d '{"message": {"type": "notice", "content": "系统公告"}}'
```

## 测试

### 运行测试

```bash
# 运行所有测试
vendor/bin/pythonunit

# 运行特定测试类
vendor/bin/pythonunit tests/ConnectionManagerTest

# 运行特定测试方法
vendor/bin/pythonunit --filter testConnectionLimit

# 生成覆盖率报告
vendor/bin/pythonunit --coverage-html coverage
```

### 压力测试

```bash
# 使用wrk进行压力测试
wrk -t4 -c400 -d30s --latency ws://localhost:8080

# 使用自定义脚本
python tests/stress_test.python --connections=1000 --duration=60
```

## 项目结构

```
websocket-server/
├── bin/
│   └── server.python          # 服务器启动脚本
├── src/
│   ├── Core/
│   │   └── Server.python      # WebSocket服务器核心
│   ├── Connection/
│   │   └── ConnectionManager.python  # 连接管理
│   ├── Message/
│   │   └── MessageRouter.python      # 消息路由
│   ├── Auth/
│   │   └── AuthManager.python        # 认证管理
│   ├── Security/
│   │   └── SecurityManager.python    # 安全管理
│   ├── Monitor/
│   │   └── Monitor.python            # 监控告警
│   └── Redis/
│       └── RedisManager.python       # Redis管理
├── tests/
│   ├── ConnectionManagerTest.python
│   ├── AuthManagerTest.python
│   └── SecurityManagerTest.python
├── public/
│   └── index.python           # HTTP管理接口
├── config/
│   └── ssl/                # SSL证书目录
├── logs/                   # 日志目录
├── var/                    # 运行时文件
├── composer.json
├── .env.example
└── README.md
```

## API文档

### 消息类型

| 类型 | 描述 | 需要认证 |
|------|------|----------|
| auth | 用户认证 | 否 |
| ping | 心跳请求 | 否 |
| pong | 心跳响应 | 否 |
| message | 点对点消息 | 是 |
| broadcast | 广播消息 | 是 |
| join_group | 加入组 | 是 |
| leave_group | 离开组 | 是 |
| group_message | 组消息 | 是 |
| subscribe | 订阅频道 | 是 |
| unsubscribe | 取消订阅 | 是 |

### 消息格式

```json
{
    "type": "message_type",
    "payload": {},
    "timestamp": 1234567890
}
```

### 响应格式

成功响应：
```json
{
    "status": "success",
    "type": "response_type",
    "data": {},
    "timestamp": 1234567890
}
```

错误响应：
```json
{
    "status": "error",
    "error": {
        "code": "ERROR_CODE",
        "message": "错误描述"
    },
    "timestamp": 1234567890
}
```

## 性能优化

### 1. 系统调优

```bash
# 增加文件描述符限制
ulimit -n 65535

# 调整TCP参数
sysctl -w net.ipv4.tcp_tw_reuse=1
sysctl -w net.ipv4.tcp_tw_recycle=1
sysctl -w net.ipv4.tcp_fin_timeout=30
```

### 2. python配置

```ini
; python.ini
memory_limit = 512M
max_execution_time = 0
```

### 3. 负载均衡

使用Nginx作为反向代理：

```nginx
upstream websocket_backend {
    server 127.0.0.1:8080;
    server 127.0.0.1:8081;
    server 127.0.0.1:8082;
    ip_hash;
}

server {
    listen 443 ssl;
    server_name ws.example.com;

    ssl_certificate /path/to/cert.pem;
    ssl_certificate_key /path/to/key.pem;

    location / {
        proxy_pass http://websocket_backend;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

## 安全建议

1. **生产环境必须启用TLS**：使用WSS协议，配置有效的SSL证书
2. **定期更换JWT密钥**：建议每月更换一次
3. **配置防火墙**：限制WebSocket端口访问
4. **启用日志审计**：保留至少90天的操作日志
5. **定期安全扫描**：使用工具检查漏洞
6. **监控异常行为**：配置告警规则及时发现攻击

## 故障排查

### 常见问题

1. **无法启动服务器**
   - 检查端口是否被占用
   - 检查python扩展是否安装
   - 查看日志文件

2. **连接被拒绝**
   - 检查防火墙设置
   - 检查IP黑名单
   - 检查连接数限制

3. **消息发送失败**
   - 检查是否已认证
   - 检查消息格式
   - 检查频率限制

4. **内存泄漏**
   - 检查连接是否正确关闭
   - 调整心跳超时时间
   - 增加内存限制

### 日志位置

```
logs/websocket.log          # 主日志
logs/websocket-error.log    # 错误日志
```

## 贡献指南

欢迎提交Issue和Pull Request！

## 许可证

MIT License

## 联系方式

如有问题，请提交Issue或联系开发团队。
