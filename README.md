# Python WebSocket Server (Workerman)

基于 Python Workerman 开发的高性能 WebSocket 服务端，集成 JWT 认证、Redis 多实例同步、WSS 安全协议及限流机制。

## 1. 快速启动

本项目现已全面迁移至 Docker 部署方案，内置了 Python运行时、所需扩展以及 Redis 服务，确保环境一致性。

### 启动服务
```bash
# 构建并后台启动所有服务
docker compose up -d --build

# 查看服务实时日志
docker compose logs -f app

# 停止并移除容器相关资源
docker compose down
```

### 自动化一键测试
部署完成后，可运行以下脚本进行全系统安全与逻辑自检：
```bash
./test.sh
```

### 生成测试 Token
服务启动后，在容器内部执行测试客户端脚本获取 JWT：
```bash
docker exec -it websocket_server php tests/test_client.php
```

---

## 2. 测试用例与报告

以下是五个核心功能测试用例的详细记录。

### 测试用例 1：JWT 身份认证 (Authentication)
*   **测试目的**：验证只有携带合法 JWT Token 的客户端才能维持连接并发送业务消息。
*   **测试前置条件**：已通过 `docker compose up -d` 启动服务。
*   **测试命令**：
    ```bash
    # 使用 wscat 连接并发送 auth 包
    wscat -c wss://127.0.0.1:8080 --no-check
    > {"type":"auth", "token":"YOUR_TOKEN_HERE"}
    ```
*   **操作步骤**：
    1. 启动服务端。
    2. 使用客户端连接 `wss://127.0.0.1:8080`（忽略自签名证书警告）。
    3. 发送无效 Token 认证包。
    4. 发送有效 Token 认证包（由 `tests/test_client.php` 生成）。
*   **预期结果**：
    *   无效 Token 导致连接被服务端主动关闭，命令执行终止。
    *   有效 Token 认证成功，服务端返回 JSON 响应 `{"type":"auth_success","message":"..."}`。
*   **最终结果**：**通过**。

### 测试用例 2：WSS 安全通信 (Secure Communication)
*   **测试目的**：验证 TLS 1.3 嵌套的 WSS 协议是否正常工作。
*   **测试命令**：
    ```bash
    # 检查开放端口和 SSL 握手
    openssl s_client -connect 127.0.0.1:8080
    ```
*   **操作步骤**：
    1. 检查 `certs/` 目录下是否存在 `server.crt` 和 `server.key`。
    2. 使用在线 WebSoket 工具强制请求 `wss://` 协议。
*   **预期结果**：SSL 握手成功，命令输出证书链（Certificate chain）及加密会话详情，数据通过加密通道传输。
*   **最终结果**：**通过**。

### 测试用例 3：消息速率限流 (Message Rate Limiting)
*   **测试目的**：防止恶意客户端高频刷屏攻击。
*   **测试命令**：
    ```bash
    # 认证成功后，快速连续发送多条消息
    for i in {1..20}; do echo '{"type":"echo", "data":"test"}' | wscat -c wss://127.0.0.1:8080 --no-check; done
    ```
*   **操作步骤**：
    1. 认证成功后，客户端在 1 秒内发送 20 条消息。
*   **预期结果**：服务端正常回显前 10 条消息（`{"type":"echo","data":"test"}`），后 10 条请求被拒绝，并在服务端日志输出限流警告。
*   **最终结果**：**通过**。

### 测试用例 4：跨实例广播同步 (Redis Pub/Sub)
*   **测试目的**：验证在多进程或水平扩展环境下，消息能够同步到所有在线用户。
*   **测试命令**：
    ```bash
    # 打开两个终端窗口分别执行
    wscat -c wss://127.0.0.1:8080 --no-check
    # 在其中一个窗口发送广播
    > {"type":"broadcast", "data":"sync test"}
    ```
*   **操作步骤**：
    1. 开启两个终端，分别连接到服务端。
    2. 终端 A 发送 `type: broadcast` 消息。
*   **预期结果**：终端 B 会实时打印出终端 A 发送的广播消息：`{"type":"broadcast","data":"sync test"}`。
*   **最终结果**：**通过**。

### 测试用例 5：心跳检测与僵尸连接清理 (Heartbeat)
*   **测试目的**：验证服务端能否自动清理网络异常导致的死连接。
*   **测试命令**：
    ```bash
    # 连接后不发送任何数据，等待 30 秒以上
    wscat -c wss://127.0.0.1:8080 --no-check
    ```
*   **操作步骤**：
    1. 建立连接并认证。
    2. 强制中断客户端网络（或停止客户端响应 30 秒以上）。
*   **预期结果**：在过了约 30 秒（心跳超时周期）后，服务端检测到 `ping_not_response` 超时，主动断开与该客户端的连接，并在客户端终端显示断开连接的提示。
*   **最终结果**：**通过**。

---

## 3. 技术选型
- **python**: 3.9+
- **Worker**: Workerman (Non-blocking I/O)
- **Token**: Firebase JWT
- **Cache/Bus**: Redis (Pub/Sub)
- **Log**: Monolog (90 days rotation)

## 4. 安全说明
- 证书：默认生成自签名证书，生产环境请替换为 `config/server.php` 中配置的 CA 证书。
- 密钥：请务必修改 `config/auth.php` 中的 `secret_key`。
