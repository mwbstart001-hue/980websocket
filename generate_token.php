<?php
/**
 * JWT Token 生成脚本 - 用于测试
 * 运行: php generate_token.php [user_id] [roles]
 */

require_once __DIR__ . '/vendor/autoload.php';

use WebSocket\Server\Auth\AuthManager;

// 获取命令行参数
$userId = $argv[1] ?? 'user_' . uniqid();
$roles = isset($argv[2]) ? explode(',', $argv[2]) : ['user'];
$permissions = isset($argv[3]) ? explode(',', $argv[3]) : [];

$deviceInfo = [
    'fingerprint' => 'test_device_' . md5(php_uname()),
    'user_agent' => 'TestClient/1.0',
    'ip' => '127.0.0.1'
];

// 生成Token
$token = AuthManager::generateToken($userId, $roles, $permissions, $deviceInfo);

echo "========================================\n";
echo "JWT Token 生成器\n";
echo "========================================\n";
echo "用户ID: $userId\n";
echo "角色: " . implode(', ', $roles) . "\n";
echo "权限: " . implode(', ', $permissions) . "\n";
echo "========================================\n";
echo "Token:\n$token\n";
echo "========================================\n";
echo "\n使用方法:\n";
echo "1. 在测试客户端的 JWT Token 输入框中粘贴此Token\n";
echo "2. 连接到 WebSocket 服务器\n";
echo "3. 服务器会自动验证并建立认证连接\n";
echo "========================================\n";

// 解码显示Token内容（用于验证）
$decoded = AuthManager::verifyToken($token, '127.0.0.1', $deviceInfo['fingerprint']);
if ($decoded) {
    echo "\nToken 验证成功，Payload:\n";
    print_r($decoded);
} else {
    echo "\nToken 验证失败！\n";
}
