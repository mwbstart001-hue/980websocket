#ifndef __ALGORITHM_H
#define __ALGORITHM_H

#include <stdint.h>
#include "../Drivers/actuator.h"
#include "../Drivers/sensor.h"

// 香薰模式定义
typedef enum {
    SCENE_SLEEP,
    SCENE_WORK,
    SCENE_RELAX
} SceneMode_t;

// 切换当前香薰场景
void Algo_SetScene(SceneMode_t scene);
SceneMode_t Algo_GetScene(void);

// 输入环境温湿度，获取计算后的自动雾化等级
MistLevel_t Algo_CalculateMist(const SensorData_t* data);

#endif
