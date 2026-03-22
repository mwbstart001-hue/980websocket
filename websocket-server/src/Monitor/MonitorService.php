<?php

declare(strict_types=1);

namespace WebSocketServer\Monitor;

use WebSocketServer\Config;

class MonitorService
{
    private array $metrics = [];
    private array $alerts = [];
    private array $logBuffer = [];
    private int $bufferSize = 1000;
    private bool $enabled;
    private string $logPath;
    private string $logLevel;
    private int $retentionDays;
    private array $thresholds = [];
    private array $alertCallbacks = [];

    private const LEVELS = [
        'debug' => 0,
        'info' => 1,
        'warning' => 2,
        'error' => 3,
        'critical' => 4,
    ];

    public function __construct()
    {
        $config = Config::getInstance()->getMonitorConfig();
        $this->enabled = $config['enabled'];
        $this->logPath = dirname(__DIR__, 2) . '/' . $config['log_path'];
        $this->logLevel = $config['log_level'];
        $this->retentionDays = $config['retention_days'];

        $this->initializeLogDirectory();
        $this->setDefaultThresholds();
    }

    private function initializeLogDirectory(): void
    {
        $dir = dirname($this->logPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    private function setDefaultThresholds(): void
    {
        $this->thresholds = [
            'connection.count' => ['warning' => 8000, 'critical' => 10000],
            'connection.error_rate' => ['warning' => 0.05, 'critical' => 0.1],
            'message.rate' => ['warning' => 1000, 'critical' => 5000],
            'message.error_rate' => ['warning' => 0.01, 'critical' => 0.05],
            'memory.usage' => ['warning' => 0.8, 'critical' => 0.95],
            'cpu.usage' => ['warning' => 0.7, 'critical' => 0.9],
        ];
    }

    public function recordMetric(string $name, float|int $value, array $tags = []): void
    {
        if (!$this->enabled) {
            return;
        }

        $timestamp = microtime(true);

        if (!isset($this->metrics[$name])) {
            $this->metrics[$name] = [];
        }

        $this->metrics[$name][] = [
            'value' => $value,
            'timestamp' => $timestamp,
            'tags' => $tags,
        ];

        if (count($this->metrics[$name]) > $this->bufferSize) {
            array_shift($this->metrics[$name]);
        }

        $this->checkThreshold($name, $value, $tags);
    }

    public function incrementMetric(string $name, float|int $increment = 1, array $tags = []): void
    {
        $current = $this->getLatestMetric($name);
        $newValue = ($current ?? 0) + $increment;
        $this->recordMetric($name, $newValue, $tags);
    }

    public function decrementMetric(string $name, float|int $decrement = 1, array $tags = []): void
    {
        $current = $this->getLatestMetric($name);
        $newValue = ($current ?? 0) - $decrement;
        $this->recordMetric($name, $newValue, $tags);
    }

    public function getLatestMetric(string $name): ?float
    {
        if (!isset($this->metrics[$name]) || empty($this->metrics[$name])) {
            return null;
        }

        $last = end($this->metrics[$name]);
        return (float)$last['value'];
    }

    public function getMetricHistory(string $name, ?int $limit = null): array
    {
        if (!isset($this->metrics[$name])) {
            return [];
        }

        $history = $this->metrics[$name];

        if ($limit !== null) {
            $history = array_slice($history, -$limit);
        }

        return $history;
    }

    public function getMetricStats(string $name, int $period = 60): array
    {
        $history = $this->getMetricHistory($name);
        $cutoff = microtime(true) - $period;

        $values = array_filter(
            $history,
            fn($entry) => $entry['timestamp'] >= $cutoff
        );

        $values = array_column($values, 'value');

        if (empty($values)) {
            return [
                'count' => 0,
                'min' => null,
                'max' => null,
                'avg' => null,
                'sum' => null,
            ];
        }

        return [
            'count' => count($values),
            'min' => min($values),
            'max' => max($values),
            'avg' => array_sum($values) / count($values),
            'sum' => array_sum($values),
        ];
    }

    private function checkThreshold(string $name, float|int $value, array $tags): void
    {
        if (!isset($this->thresholds[$name])) {
            return;
        }

        $threshold = $this->thresholds[$name];

        if (isset($threshold['critical']) && $value >= $threshold['critical']) {
            $this->triggerAlert('critical', $name, $value, $threshold['critical'], $tags);
        } elseif (isset($threshold['warning']) && $value >= $threshold['warning']) {
            $this->triggerAlert('warning', $name, $value, $threshold['warning'], $tags);
        }
    }

    private function triggerAlert(string $level, string $metric, mixed $value, mixed $threshold, array $tags): void
    {
        $alert = [
            'level' => $level,
            'metric' => $metric,
            'value' => $value,
            'threshold' => $threshold,
            'tags' => $tags,
            'timestamp' => time(),
        ];

        $this->alerts[] = $alert;

        $this->log($level, "Alert: {$metric} = {$value} (threshold: {$threshold})", $tags);

        foreach ($this->alertCallbacks as $callback) {
            $callback($alert);
        }
    }

    public function onAlert(callable $callback): void
    {
        $this->alertCallbacks[] = $callback;
    }

    public function setThreshold(string $metric, string $level, float $value): void
    {
        if (!isset($this->thresholds[$metric])) {
            $this->thresholds[$metric] = [];
        }
        $this->thresholds[$metric][$level] = $value;
    }

    public function log(string $level, string $message, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }

        if (!isset(self::LEVELS[$level])) {
            $level = 'info';
        }

        if (self::LEVELS[$level] < self::LEVELS[$this->logLevel]) {
            return;
        }

        $entry = [
            'timestamp' => date('Y-m-d H:i:s'),
            'level' => strtoupper($level),
            'message' => $message,
            'context' => $context,
        ];

        $this->logBuffer[] = $entry;

        if (count($this->logBuffer) >= 100) {
            $this->flushLogs();
        }
    }

    public function flushLogs(): void
    {
        if (empty($this->logBuffer)) {
            return;
        }

        $lines = array_map(function ($entry) {
            $context = !empty($entry['context']) ? ' ' . json_encode($entry['context']) : '';
            return "[{$entry['timestamp']}] [{$entry['level']}] {$entry['message']}{$context}";
        }, $this->logBuffer);

        file_put_contents(
            $this->logPath,
            implode(PHP_EOL, $lines) . PHP_EOL,
            FILE_APPEND
        );

        $this->logBuffer = [];
    }

    public function getAlerts(?string $level = null, ?int $limit = 100): array
    {
        $alerts = $this->alerts;

        if ($level !== null) {
            $alerts = array_filter($alerts, fn($a) => $a['level'] === $level);
        }

        return array_slice($alerts, -$limit);
    }

    public function clearAlerts(): void
    {
        $this->alerts = [];
    }

    public function getMetrics(): array
    {
        return array_keys($this->metrics);
    }

    public function getThresholds(): array
    {
        return $this->thresholds;
    }

    public function getSystemStats(): array
    {
        return [
            'memory_usage' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'memory_limit' => ini_get('memory_limit'),
            'uptime' => time() - $_SERVER['REQUEST_TIME'] ?? time(),
            'php_version' => PHP_VERSION,
            'metrics_count' => count($this->metrics),
            'alerts_count' => count($this->alerts),
            'log_buffer_size' => count($this->logBuffer),
        ];
    }

    public function cleanup(): void
    {
        $this->flushLogs();

        $cutoff = microtime(true) - ($this->retentionDays * 86400);

        foreach ($this->metrics as $name => $entries) {
            $this->metrics[$name] = array_filter(
                $entries,
                fn($entry) => $entry['timestamp'] >= $cutoff
            );
        }

        $alertCutoff = time() - ($this->retentionDays * 86400);
        $this->alerts = array_filter(
            $this->alerts,
            fn($alert) => $alert['timestamp'] >= $alertCutoff
        );
    }

    public function exportMetrics(?string $name = null): array
    {
        if ($name !== null) {
            return $this->getMetricHistory($name);
        }

        return $this->metrics;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }
}
