<?php
/**
 * 简易测试客户端 (PHP CLI)
 * 注意：由于服务端开启了 WSS (SSL)，连接时需要处理证书验证（开发环境通常忽略）
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Modules\AuthProvider;

$auth = new AuthProvider();

// 1. 生成普通用户 Token
$userToken = $auth->generate(1001, 'user');

// 2. 生成管理员 Token
$adminToken = $auth->generate(8888, 'admin');

echo "=== 测试 Token 生成 ===\n";
echo "普通用户 Token: $userToken\n";
echo "管理员 Token: $adminToken\n\n";

echo "=== 测试指令说明 ===\n";
echo "1. 认证 (普通用户):\n";
echo json_encode(['type' => 'auth', 'token' => $userToken]) . "\n";
echo "2. 认证 (管理员):\n";
echo json_encode(['type' => 'auth', 'token' => $adminToken]) . "\n";
echo "3. 广播消息 (需要 user 权限):\n";
echo json_encode(['type' => 'broadcast', 'data' => 'Hello World!']) . "\n";
echo "4. 系统状态 (需要 admin 权限):\n";
echo json_encode(['type' => 'sys_status', 'data' => []]) . "\n";
echo "5. 恶意输入测试 (XSS 过滤):\n";
echo json_encode(['type' => 'echo', 'data' => '<script>alert(1)</script>']) . "\n";
