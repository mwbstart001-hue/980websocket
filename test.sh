#!/bin/bash

# WebSocket 服务一键部署后自检脚本
# 路径: ./test.sh

# 颜色定义
GREEN='\033[0;32m'
RED='\033[0;31m'
NC='\033[0m' # No Color

echo -e "${GREEN}>>> 开始系统自动化测试报告...${NC}"

# 1. 检查容器状态
echo -e "\n1. 检查 Docker 容器运行状态:"
STATUS=$(docker compose ps --format json | grep "websocket_server")
if [[ $STATUS == *"running"* ]]; then
    echo -e "   [${GREEN}OK${NC}] 容器 websocket_server 正在运行"
else
    echo -e "   [${RED}ERROR${NC}] 容器未运行, 请先执行 docker compose up -d"
    exit 1
fi

# 2. 执行内部逻辑测试
echo -e "\n2. 执行核心组件自检 (PHP 内部逻辑):"
docker exec websocket_server php tests/check_logic.php
if [ $? -eq 0 ]; then
    echo -e "   [${GREEN}OK${NC}] 内部逻辑测试全部通过"
else
    echo -e "   [${RED}FAIL${NC}] 内部逻辑测试存在异常"
    exit 1
fi

# 3. 检查安全日志
echo -e "\n3. 检查日志服务状态:"
LOG_EXIST=$(docker exec websocket_server ls /app/logs/server.log)
if [ $? -eq 0 ]; then
    echo -e "   [${GREEN}OK${NC}] 日志文件已生成"
else
    echo -e "   [${RED}WARN${NC}] 未发现日志文件"
fi

echo -e "\n${GREEN}========================================${NC}"
echo -e "${GREEN}系统检测完成! 请确保环境防火墙已开放 8080 端口。${NC}"
echo -e "${GREEN}========================================${NC}"
