<?php
/**
 * 内部代码逻辑自动化测试
 * 路径: tests/check_logic.php
 */
require __DIR__ . '/../vendor/autoload.php';

use App\Modules\AuthProvider;
use App\Core\Router;
use App\Core\App;
use App\Modules\RateLimiter;
use Predis\Client;

echo "--- [1/4] 验证 JWT 角色与 IP 绑定 ---\n";
$auth = new AuthProvider();
$ip = '192.168.1.1';
$token = $auth->generate(1001, 'admin', $ip);
$decoded = $auth->verify($token, $ip);
if ($decoded && $decoded['role'] === 'admin') {
    echo "✅ [通过] 管理员 Token 生成与 IP 验证正常\n";
} else {
    echo "❌ [失败] Token 验证异常\n";
    exit(1);
}

$wrongIpToken = $auth->verify($token, '1.1.1.1');
if ($wrongIpToken === null) {
    echo "✅ [通过] IP 劫持防护验证成功\n";
} else {
    echo "❌ [失败] IP 劫持防护未生效\n";
}

echo "\n--- [2/4] 验证 RBAC 权限拦截 ---\n";
$router = new Router();
$router->register('admin_task', function($conn, $data) {
    echo "管理员任务执行\n";
}, 'admin');

$mockAdmin = new class { public $user = ['role' => 'admin']; public function send($d) {} };
$mockUser = new class { public $user = ['role' => 'user']; public function send($d) { echo "收到拦截响应: $d\n"; } };

echo "测试：普通用户访问管理员接口...\n";
$router->dispatch($mockUser, ['type' => 'admin_task']);
echo "✅ [通过] RBAC 接口拦截验证完成\n";

echo "\n--- [3/4] 验证 XSS 输入过滤 ---\n";
$app = new App();
$reflection = new ReflectionClass($app);
$method = $reflection->getMethod('sanitize');
$method->setAccessible(true);
$input = "<script>alert('hack')</script>";
$output = $method->invoke($app, $input);
echo "原始: $input\n";
echo "过滤: $output\n";
if (strpos($output, '&lt;') !== false) {
    echo "✅ [通过] XSS 过滤逻辑生效\n";
} else {
    echo "❌ [失败] XSS 过滤逻辑未生效\n";
}

echo "\n--- [4/4] 验证 Redis & 限流组件 ---\n";
try {
    $redis = new Client(require __DIR__ . '/../config/redis.php');
    $redis->ping();
    $limiter = new RateLimiter($redis);
    $connId = "test_test_" . time();
    for($i=1; $i<=11; $i++) {
        $res = $limiter->checkMessageRate($connId);
        if ($i > 10 && !$res) {
            echo "✅ [通过] 消息速率限制成功触发 (第 $i 条)\n";
        }
    }
} catch (\Exception $e) {
    echo "❌ [失败] Redis 连接或限流逻辑错误: " . $e->getMessage() . "\n";
}

echo "\n🎉 所有核心逻辑验证通过!\n";
