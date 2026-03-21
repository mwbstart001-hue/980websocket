<?php
/**
 * WebSocket 服务基本配置
 */

return [
    'listen' => 'websocket://0.0.0.0:8080', // 监听地址和端口
    'context' => [
        'ssl' => [
            'local_cert'        => __DIR__ . '/../certs/server.crt',
            'local_pk'          => __DIR__ . '/../certs/server.key',
            'verify_peer'       => false,
            // 强化 TLS 配置
            'crypto_type'       => STREAM_CRYPTO_METHOD_TLSv1_3_SERVER, // 强制 TLS 1.3
            'ciphers'           => 'TLS_AES_128_GCM_SHA256:TLS_AES_256_GCM_SHA384:TLS_CHACHA20_POLY1305_SHA256',
            'security_level'    => 2,
        ]
    ],
    'worker_count' => 4,
    'name' => 'PHP-WS-Server',
    'heartbeat_interval' => 30, // 心跳间隔
    'max_connections_per_ip' => 10, // 单 IP 最大连接数
    'conn_request_per_minute' => 100, // 单 IP 每分钟最大连接请求
    'max_message_size' => 1024 * 1024, // 单条消息最大 1MB
    'msg_rate_per_second' => 10, // 每个连接每秒最多消息数
];
