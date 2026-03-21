FROM gcc:8.5

WORKDIR /app
COPY . .

# 编译模拟测试程序
RUN gcc -o smart_aroma main.c \
    Core/logger.c Core/fsm.c Core/algorithm.c \
    Drivers/sensor.c Drivers/actuator.c Drivers/oled.c Drivers/input.c \
    App/admin_menu.c App/timer_manager.c \
    -I.

CMD ["./smart_aroma"]
