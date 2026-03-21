#include "Core/logger.h"
#include "Core/fsm.h"
#include "Core/algorithm.h"
#include "Drivers/sensor.h"
#include "Drivers/actuator.h"
#include "Drivers/oled.h"
#include "Drivers/input.h"
#include "App/admin_menu.h"
#include "App/timer_manager.h"
#include <unistd.h>

int main() {
    // 1. 系统初始化
    Logger_Init();
    Admin_Init();
    Sensor_Init();
    Actuator_Init();
    OLED_Init();
    Input_Init();
    Timer_Init(3600); // 1 hour session
    FSM_Init();
    Algo_SetScene(SCENE_WORK); // 初始模式设为工作模式

    // 2. 开机动画与指示灯联动
    Actuator_SetLED(1);
    OLED_ShowAnimation();
    Log_Info("System Started Successfully.");

    // 3. 主循环
    uint32_t loop_cnt = 0;
    while(1) {
        FSM_Tick();
        Input_Process_Scan();
        
        if (loop_cnt % 10 == 0) { // 每秒左右刷新显示
            Timer_Tick_1s();
            SensorData_t data;
            Sensor_Read(&data);
            OLED_ShowMainScreen(data.temperature, data.humidity, Timer_GetRemaining(), g_Config.current_role, Algo_GetScene());
        }

        Logger_Flush();
        loop_cnt++;
        usleep(100000); // 100ms
        
        if (loop_cnt > 100) break; // 模拟运行一段时间后退出（以便 Docker 测试）
    }

    return 0;
}
