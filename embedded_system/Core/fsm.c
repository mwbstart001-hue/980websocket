#include "fsm.h"
#include "logger.h"
#include "algorithm.h"
#include "../Drivers/sensor.h"
#include "../Drivers/actuator.h"

static SystemState_t currentState = STATE_IDLE;
static uint32_t idleCounter = 0;
const uint32_t IDLE_THRESHOLD = 100; // 模拟阈值

void FSM_Init(void) {
    currentState = STATE_WORKING;
    Log_Info("System FSM Initialized: WORKING");
}

void FSM_Tick(void) {
    SensorData_t data;
    Sensor_Read(&data);

    switch (currentState) {
        case STATE_IDLE:
            if (data.person_detected) {
                currentState = STATE_WORKING;
                Log_Warn("Person Detected! Switching to WORKING");
                Actuator_SetLED(1);
            }
            break;

        case STATE_WORKING:
            if (!data.person_detected) {
                idleCounter++;
                if (idleCounter > IDLE_THRESHOLD) {
                    currentState = STATE_IDLE;
                    Log_Info("No person for long time. Entering IDLE (Power Saving)");
                    Actuator_SetMist(MODE_OFF);
                    Actuator_SetLED(0);
                    idleCounter = 0;
                }
            } else {
                idleCounter = 0;
                // 启用预设模式与自适应算法动态计算所需雾化档位
                MistLevel_t target_mist_lvl = Algo_CalculateMist(&data);
                Actuator_SetMist(target_mist_lvl);
            }
            break;

        case STATE_ADMIN:
            // 管理员模式不检测传感器触发，由手动退出
            break;
        
        default:
            break;
    }
}
