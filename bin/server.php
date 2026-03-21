#!/usr/bin/env php
<?php

require __DIR__ . '/../vendor/autoload.php';

use App\Core\App;
use App\Modules\Logger;

try {
    $app = new App();
    $app->run();
} catch (\Exception $e) {
    echo "服务启动失败: " . $e->getMessage() . PHP_EOL;
    Logger::getInstance()->error("Critical Error: " . $e->getMessage());
    exit(1);
}
