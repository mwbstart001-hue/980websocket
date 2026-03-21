<?php
/**
 * JWT 认证配置
 */

return [
    'secret_key' => 'your-super-safe-secret-key-change-me-in-production', // 签名密钥
    'algorithm' => 'HS256', // 加密算法
    'token_ttl' => 3600, // Token 有效期（秒）
];
