<?php

declare(strict_types=1);

namespace WebSocketServer\Monitor;

use WebSocketServer\Connection\ConnectionManager;
use Psr\Log\LoggerInterface;

/**
 * 监控器
 * 
 * 负责监控服务器运行状态、性能指标收集、异常检测和告警
 * 支持实时监控、日志记录、统计报表等功能
 * 
 * @package WebSocketServer\Monitor
 */
class Monitor
{
    /**
     * @var ConnectionManager 连接管理器
     */
    private ConnectionManager $connectionManager;

    /**
     * @var LoggerInterface 日志记录器
     */
    private LoggerInterface $logger;

    /**
     * @var array 性能指标数据
     */
    private array $metrics = [];

    /**
     * @var array 历史指标数据
     */
    private array $metricsHistory = [];

    /**
     * @var int 历史数据最大保留条数
     */
    private int $maxHistorySize = 1440; // 24小时，每分钟一条

    /**
     * @var array 告警规则
     */
    private array $alertRules = [];

    /**
     * @var array 告警历史
     */
    private array $alertHistory = [];

    /**
     * @var int 启动时间
     */
    private int $startTime;

    /**
     * @var array 消息统计
     */
    private array $messageStats = [
        'total_received' => 0,
        'total_sent' => 0,
        'errors' => 0,
        'by_type' => [],
    ];

    /**
     * @var array 连接统计
     */
    private array $connectionStats = [
        'total_connections' => 0,
        'total_disconnections' => 0,
        'peak_connections' => 0,
        'current_connections' => 0,
    ];

    /**
     * 构造函数
     * 
     * @param ConnectionManager $connectionManager 连接管理器
     * @param LoggerInterface $logger 日志记录器
     */
    public function __construct(
        ConnectionManager $connectionManager,
        LoggerInterface $logger
    ) {
        $this->connectionManager = $connectionManager;
        $this->logger = $logger;
        $this->startTime = time();

        $this->initializeAlertRules();
    }

    /**
     * 初始化告警规则
     * 
     * @return void
     */
    private function initializeAlertRules(): void
    {
        $this->alertRules = [
            'high_connections' => [
                'condition' => fn($metrics) => $metrics['connections'] > 8000,
                'level' => 'warning',
                'message' => '连接数过高',
                'cooldown' => 300, // 5分钟冷却
            ],
            'high_memory' => [
                'condition' => fn($metrics) => $metrics['memory_usage_percent'] > 80,
                'level' => 'warning',
                'message' => '内存使用率过高',
                'cooldown' => 300,
            ],
            'high_error_rate' => [
                'condition' => fn($metrics) => $metrics['error_rate'] > 0.05,
                'level' => 'critical',
                'message' => '错误率过高',
                'cooldown' => 60,
            ],
            'low_heartbeat' => [
                'condition' => fn($metrics) => $metrics['heartbeat_failure_rate'] > 0.1,
                'level' => 'warning',
                'message' => '心跳检测失败率过高',
                'cooldown' => 300,
            ],
        ];
    }

    /**
     * 收集性能指标
     * 
     * @return array 当前指标数据
     */
    public function collectMetrics(): array
    {
        $now = time();
        $uptime = $now - $this->startTime;

        // 获取系统资源使用情况
        $memoryUsage = memory_get_usage(true);
        $memoryPeak = memory_get_peak_usage(true);
        $memoryLimit = $this->getMemoryLimit();

        // 计算内存使用百分比
        $memoryUsagePercent = $memoryLimit > 0 
            ? ($memoryUsage / $memoryLimit) * 100 
            : 0;

        // 获取连接统计
        $currentConnections = $this->connectionManager->getConnectionCount();
        $this->connectionStats['current_connections'] = $currentConnections;
        
        if ($currentConnections > $this->connectionStats['peak_connections']) {
            $this->connectionStats['peak_connections'] = $currentConnections;
        }

        // 构建指标数据
        $metrics = [
            'timestamp' => $now,
            'uptime' => $uptime,
            'connections' => $currentConnections,
            'memory_usage' => $memoryUsage,
            'memory_peak' => $memoryPeak,
            'memory_limit' => $memoryLimit,
            'memory_usage_percent' => round($memoryUsagePercent, 2),
            'messages_received' => $this->messageStats['total_received'],
            'messages_sent' => $this->messageStats['total_sent'],
            'errors' => $this->messageStats['errors'],
            'error_rate' => $this->calculateErrorRate(),
            'total_connections' => $this->connectionStats['total_connections'],
            'total_disconnections' => $this->connectionStats['total_disconnections'],
            'peak_connections' => $this->connectionStats['peak_connections'],
        ];

        // 保存当前指标
        $this->metrics = $metrics;

        // 添加到历史记录
        $this->metricsHistory[] = $metrics;
        
        // 限制历史记录大小
        if (count($this->metricsHistory) > $this->maxHistorySize) {
            array_shift($this->metricsHistory);
        }

        // 检查告警
        $this->checkAlerts($metrics);

        // 记录日志
        $this->logger->info('性能指标收集', $metrics);

        return $metrics;
    }

    /**
     * 记录消息接收
     * 
     * @param string $type 消息类型
     * @return void
     */
    public function recordMessageReceived(string $type = 'unknown'): void
    {
        $this->messageStats['total_received']++;
        
        if (!isset($this->messageStats['by_type'][$type])) {
            $this->messageStats['by_type'][$type] = ['received' => 0, 'sent' => 0];
        }
        
        $this->messageStats['by_type'][$type]['received']++;
    }

    /**
     * 记录消息发送
     * 
     * @param string $type 消息类型
     * @return void
     */
    public function recordMessageSent(string $type = 'unknown'): void
    {
        $this->messageStats['total_sent']++;
        
        if (!isset($this->messageStats['by_type'][$type])) {
            $this->messageStats['by_type'][$type] = ['received' => 0, 'sent' => 0];
        }
        
        $this->messageStats['by_type'][$type]['sent']++;
    }

    /**
     * 记录错误
     * 
     * @param string $errorType 错误类型
     * @param string $message 错误消息
     * @return void
     */
    public function recordError(string $errorType, string $message): void
    {
        $this->messageStats['errors']++;
        
        $this->logger->error('监控记录到错误', [
            'error_type' => $errorType,
            'message' => $message,
        ]);
    }

    /**
     * 记录连接建立
     * 
     * @return void
     */
    public function recordConnection(): void
    {
        $this->connectionStats['total_connections']++;
    }

    /**
     * 记录连接断开
     * 
     * @return void
     */
    public function recordDisconnection(): void
    {
        $this->connectionStats['total_disconnections']++;
    }

    /**
     * 检查告警
     * 
     * @param array $metrics 当前指标
     * @return void
     */
    private function checkAlerts(array $metrics): void
    {
        $now = time();

        foreach ($this->alertRules as $ruleName => $rule) {
            // 检查冷却期
            if (isset($this->alertHistory[$ruleName])) {
                $lastAlert = $this->alertHistory[$ruleName];
                if ($now - $lastAlert['timestamp'] < $rule['cooldown']) {
                    continue;
                }
            }

            // 检查条件
            $condition = $rule['condition'];
            if ($condition($metrics)) {
                $this->triggerAlert($ruleName, $rule, $metrics);
            }
        }
    }

    /**
     * 触发告警
     * 
     * @param string $ruleName 规则名称
     * @param array $rule 规则配置
     * @param array $metrics 当前指标
     * @return void
     */
    private function triggerAlert(string $ruleName, array $rule, array $metrics): void
    {
        $alert = [
            'rule' => $ruleName,
            'level' => $rule['level'],
            'message' => $rule['message'],
            'timestamp' => time(),
            'metrics' => $metrics,
        ];

        $this->alertHistory[$ruleName] = $alert;

        // 根据级别记录日志
        $logMethod = match ($rule['level']) {
            'critical' => 'critical',
            'warning' => 'warning',
            default => 'info',
        };

        $this->logger->$logMethod('告警触发', $alert);

        // TODO: 发送告警通知（邮件、短信、Webhook等）
        $this->sendAlertNotification($alert);
    }

    /**
     * 发送告警通知
     * 
     * @param array $alert 告警信息
     * @return void
     */
    private function sendAlertNotification(array $alert): void
    {
        // TODO: 实现告警通知机制
        // 可以集成邮件、短信、Slack、钉钉等通知渠道
        
        $this->logger->info('发送告警通知', [
            'alert' => $alert,
            'channels' => ['log'], // 当前仅记录到日志
        ]);
    }

    /**
     * 计算错误率
     * 
     * @return float 错误率（0-1之间）
     */
    private function calculateErrorRate(): float
    {
        $total = $this->messageStats['total_received'] + $this->messageStats['total_sent'];
        
        if ($total === 0) {
            return 0.0;
        }

        return round($this->messageStats['errors'] / $total, 4);
    }

    /**
     * 获取内存限制
     * 
     * @return int 内存限制（字节），无限制返回0
     */
    private function getMemoryLimit(): int
    {
        $limit = ini_get('memory_limit');
        
        if ($limit === '-1') {
            return 0;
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
     * 获取当前指标
     * 
     * @return array 当前指标
     */
    public function getCurrentMetrics(): array
    {
        return $this->metrics;
    }

    /**
     * 获取历史指标
     * 
     * @param int $limit 返回条数限制
     * @return array 历史指标
     */
    public function getMetricsHistory(int $limit = 100): array
    {
        $history = $this->metricsHistory;
        
        if ($limit > 0 && count($history) > $limit) {
            $history = array_slice($history, -$limit);
        }

        return $history;
    }

    /**
     * 获取消息统计
     * 
     * @return array 消息统计
     */
    public function getMessageStats(): array
    {
        return $this->messageStats;
    }

    /**
     * 获取连接统计
     * 
     * @return array 连接统计
     */
    public function getConnectionStats(): array
    {
        return $this->connectionStats;
    }

    /**
     * 获取告警历史
     * 
     * @return array 告警历史
     */
    public function getAlertHistory(): array
    {
        return $this->alertHistory;
    }

    /**
     * 获取服务器状态摘要
     * 
     * @return array 状态摘要
     */
    public function getStatusSummary(): array
    {
        $uptime = time() - $this->startTime;
        
        return [
            'status' => 'running',
            'uptime' => $this->formatDuration($uptime),
            'uptime_seconds' => $uptime,
            'connections' => [
                'current' => $this->connectionManager->getConnectionCount(),
                'peak' => $this->connectionStats['peak_connections'],
                'total' => $this->connectionStats['total_connections'],
            ],
            'messages' => [
                'received' => $this->messageStats['total_received'],
                'sent' => $this->messageStats['total_sent'],
                'errors' => $this->messageStats['errors'],
            ],
            'memory' => [
                'usage' => $this->formatBytes($this->metrics['memory_usage'] ?? 0),
                'peak' => $this->formatBytes($this->metrics['memory_peak'] ?? 0),
                'limit' => $this->formatBytes($this->metrics['memory_limit'] ?? 0),
                'usage_percent' => $this->metrics['memory_usage_percent'] ?? 0,
            ],
            'alerts' => count($this->alertHistory),
        ];
    }

    /**
     * 生成统计报表
     * 
     * @param int $hours 统计小时数
     * @return array 统计报表
     */
    public function generateReport(int $hours = 24): array
    {
        $cutoff = time() - ($hours * 3600);
        $relevantHistory = array_filter(
            $this->metricsHistory,
            fn($m) => $m['timestamp'] >= $cutoff
        );

        if (empty($relevantHistory)) {
            return [
                'period_hours' => $hours,
                'data_points' => 0,
                'message' => '无数据',
            ];
        }

        $connections = array_column($relevantHistory, 'connections');
        $memoryUsage = array_column($relevantHistory, 'memory_usage_percent');

        return [
            'period_hours' => $hours,
            'data_points' => count($relevantHistory),
            'connections' => [
                'avg' => round(array_sum($connections) / count($connections), 2),
                'max' => max($connections),
                'min' => min($connections),
            ],
            'memory' => [
                'avg_percent' => round(array_sum($memoryUsage) / count($memoryUsage), 2),
                'max_percent' => max($memoryUsage),
                'min_percent' => min($memoryUsage),
            ],
            'messages' => [
                'total_received' => $this->messageStats['total_received'],
                'total_sent' => $this->messageStats['total_sent'],
                'error_rate' => $this->calculateErrorRate(),
            ],
            'uptime_percent' => 100.0, // 假设服务一直运行
        ];
    }

    /**
     * 格式化字节数
     * 
     * @param int $bytes 字节数
     * @return string 格式化后的字符串
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $unitIndex = 0;

        while ($bytes >= 1024 && $unitIndex < count($units) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        return round($bytes, 2) . ' ' . $units[$unitIndex];
    }

    /**
     * 格式化持续时间
     * 
     * @param int $seconds 秒数
     * @return string 格式化后的字符串
     */
    private function formatDuration(int $seconds): string
    {
        $days = floor($seconds / 86400);
        $hours = floor(($seconds % 86400) / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;

        $parts = [];
        
        if ($days > 0) {
            $parts[] = "{$days}天";
        }
        if ($hours > 0) {
            $parts[] = "{$hours}小时";
        }
        if ($minutes > 0) {
            $parts[] = "{$minutes}分钟";
        }
        if ($secs > 0 || empty($parts)) {
            $parts[] = "{$secs}秒";
        }

        return implode('', $parts);
    }

    /**
     * 重置统计
     * 
     * @return void
     */
    public function resetStats(): void
    {
        $this->messageStats = [
            'total_received' => 0,
            'total_sent' => 0,
            'errors' => 0,
            'by_type' => [],
        ];

        $this->connectionStats = [
            'total_connections' => 0,
            'total_disconnections' => 0,
            'peak_connections' => 0,
            'current_connections' => 0,
        ];

        $this->metricsHistory = [];
        $this->alertHistory = [];

        $this->logger->info('统计数据已重置');
    }

    /**
     * 添加自定义告警规则
     * 
     * @param string $name 规则名称
     * @param callable $condition 条件回调
     * @param string $level 告警级别
     * @param string $message 告警消息
     * @param int $cooldown 冷却时间（秒）
     * @return void
     */
    public function addAlertRule(
        string $name,
        callable $condition,
        string $level = 'warning',
        string $message = '',
        int $cooldown = 300
    ): void {
        $this->alertRules[$name] = [
            'condition' => $condition,
            'level' => $level,
            'message' => $message,
            'cooldown' => $cooldown,
        ];

        $this->logger->info('添加告警规则', ['name' => $name, 'level' => $level]);
    }
}
