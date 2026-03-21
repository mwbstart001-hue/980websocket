FROM php:8.2-cli

# 安装系统依赖
RUN apt-get update && apt-get install -y \
    libzip-dev \
    zip \
    unzip \
    && rm -rf /var/lib/apt/lists/*

# 安装 PHP 扩展 (Workerman 可选 pcntl 和 posix 提升性能，以及 sockets)
RUN docker-php-ext-install pcntl sockets zip

# 安装 Redis 扩展
RUN pecl install redis && docker-php-ext-enable redis

# 安装 Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# 设置工作目录
WORKDIR /app

# 复制项目文件
COPY . .

# 暴露端口
EXPOSE 8080

# 启动服务
CMD ["php", "bin/server.php", "start"]
