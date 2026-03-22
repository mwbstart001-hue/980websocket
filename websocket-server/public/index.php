<?php

declare(strict_types=1);

/**
 * WebSocket服务器HTTP管理接口
 *
 * 提供服务器状态查询、统计信息、管理操作等HTTP接口
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Dotenv\Dotenv;

// 加载环境变量
$envPath = __DIR__ . '/../.env';
if (file_exists($envPath)) {
    $dotenv = Dotenv::createImmutable(dirname($envPath));
    $dotenv->safeLoad();
}

// 简单的路由处理
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// API路由
$routes = [
    'GET' => [
        '/status' => 'getStatus',
        '/stats' => 'getStats',
        '/metrics' => 'getMetrics',
        '/health' => 'getHealth',
    ],
    'POST' => [
        '/broadcast' => 'postBroadcast',
        '/kick' => 'postKick',
    ],
];

// 解析路由
$path = parse_url($uri, PHP_URL_PATH);
$handler = $routes[$method][$path] ?? null;

// 设置响应头
header('Content-Type: application/json; charset=utf-8');

if ($handler && function_exists($handler)) {
    try {
        $response = $handler();
        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            'error' => 'Internal Server Error',
            'message' => $e->getMessage(),
        ]);
    }
} else {
    http_response_code(404);
    echo json_encode([
        'error' => 'Not Found',
        'message' => '请求的接口不存在',
        'available_endpoints' => array_keys($routes['GET'] ?? []),
    ]);
}

/**
 * 获取服务器状态
 *
 * @return array
 */
function getStatus(): array
{
    $pidFile = __DIR__ . '/../var/server.pid';
    $isRunning = false;
    $pid = null;

    if (file_exists($pidFile)) {
        $pid = (int)file_get_contents($pidFile);
        $isRunning = $pid > 0 && posix_kill($pid, 0);
    }

    return [
        'status' => $isRunning ? 'running' : 'stopped',
        'pid' => $pid,
        'timestamp' => time(),
        'version' => '1.0.0',
    ];
}

/**
 * 获取统计信息
 *
 * @return array
 */
function getStats(): array
{
    // 这里应该从服务器获取实时统计
    // 示例返回
    return [
        'connections' => [
            'current' => 0,
            'peak' => 0,
            'total' => 0,
        ],
        'messages' => [
            'received' => 0,
            'sent' => 0,
            'errors' => 0,
        ],
        'uptime' => 0,
        'timestamp' => time(),
    ];
}

/**
 * 获取健康状态
 *
 * @return array
 */
function getHealth(): array
{
    $checks = [
        'server' => checkServerStatus(),
        'memory' => checkMemoryUsage(),
        'disk' => checkDiskSpace(),
    ];

    $allHealthy = !in_array(false, array_column($checks, 'healthy'), true);

    return [
        'healthy' => $allHealthy,
        'checks' => $checks,
        'timestamp' => time(),
    ];
}

/**
 * 获取性能指标
 *
 * @return array
 */
function getMetrics(): array
{
    return [
        'system' => [
            'memory_usage' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'cpu_usage' => getCpuUsage(),
        ],
        'websocket' => [
            'connections' => 0,
            'messages_per_second' => 0,
        ],
        'timestamp' => time(),
    ];
}

/**
 * 广播消息
 *
 * @return array
 */
function postBroadcast(): array
{
    $input = json_decode(file_get_contents('php://input'), true);
    $message = $input['message'] ?? '';

    if (empty($message)) {
        http_response_code(400);
        return ['error' => '消息内容不能为空'];
    }

    // 这里应该将消息发送到WebSocket服务器
    // 示例返回
    return [
        'success' => true,
        'message' => '广播消息已发送',
        'recipients' => 0,
    ];
}

/**
 * 踢出连接
 *
 * @return array
 */
function postKick(): array
{
    $input = json_decode(file_get_contents('php://input'), true);
    $connectionId = $input['connection_id'] ?? '';
    $userId = $input['user_id'] ?? '';

    if (empty($connectionId) && empty($userId)) {
        http_response_code(400);
        return ['error' => '必须提供connection_id或user_id'];
    }

    // 这里应该执行踢出操作
    return [
        'success' => true,
        'message' => '连接已断开',
    ];
}

/**
 * 检查服务器状态
 *
 * @return array
 */
function checkServerStatus(): array
{
    $pidFile = __DIR__ . '/../var/server.pid';
    $isRunning = false;

    if (file_exists($pidFile)) {
        $pid = (int)file_get_contents($pidFile);
        $isRunning = $pid > 0 && posix_kill($pid, 0);
    }

    return [
        'name' => 'server',
        'healthy' => $isRunning,
        'message' => $isRunning ? '服务器运行中' : '服务器未运行',
    ];
}

/**
 * 检查内存使用
 *
 * @return array
 */
function checkMemoryUsage(): array
{
    $usage = memory_get_usage(true);
    $limit = getMemoryLimit();
    $percent = $limit > 0 ? ($usage / $limit) * 100 : 0;
    $healthy = $percent < 90;

    return [
        'name' => 'memory',
        'healthy' => $healthy,
        'message' => sprintf('内存使用: %.2f%%', $percent),
        'usage' => $usage,
        'limit' => $limit,
    ];
}

/**
 * 检查磁盘空间
 *
 * @return array
 */
function checkDiskSpace(): array
{
    $path = __DIR__ . '/..';
    $free = disk_free_space($path);
    $total = disk_total_space($path);
    $percent = (($total - $free) / $total) * 100;
    $healthy = $percent < 90;

    return [
        'name' => 'disk',
        'healthy' => $healthy,
        'message' => sprintf('磁盘使用: %.2f%%', $percent),
        'free' => $free,
        'total' => $total,
    ];
}

/**
 * 获取内存限制
 *
 * @return int
 */
function getMemoryLimit(): int
{
    $limit = ini_get('memory_limit');

    if ($limit === '-1') {
        return PHP_INT_MAX;
    }

    $unit = strtolower(substr($limit, -1));
    $value = (int) substr($limit, 0, -1);

    return match ($unit) {
        'g' => $value * 1024 * 1024 * 1024,
        'm' => $value * 1024 * 1024,
        'k' => $value * 1024,
        default => (int) $limit,
    };
}

/**
 * 获取CPU使用率
 *
 * @return float
 */
function getCpuUsage(): float
{
    if (!function_exists('sys_getloadavg')) {
        return 0.0;
    }

    $load = sys_getloadavg();
    return $load[0] * 100;
}
