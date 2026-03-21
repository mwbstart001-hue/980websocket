#include "algorithm.h"
#include "logger.h"

static SceneMode_t current_scene = SCENE_WORK; // 默认工作模式

void Algo_SetScene(SceneMode_t scene) {
    current_scene = scene;
    const char* scenes[] = {"SLEEP", "WORK", "RELAX"};
    Log_Info("Scene Changed to: %s", scenes[scene]);
}

SceneMode_t Algo_GetScene(void) {
    return current_scene;
}

MistLevel_t Algo_CalculateMist(const SensorData_t* data) {
    MistLevel_t level = MODE_OFF;
    
    switch (current_scene) {
        case SCENE_SLEEP:
            // 睡眠模式：需要安静且恒定低浓度香气。当湿度高于50%时直接关闭防凝露，否则维持最低档
            if (data->humidity > 50.0f) {
                level = MODE_OFF;
            } else {
                level = MODE_LOW;
            }
            break;
            
        case SCENE_WORK:
            // 工作模式：需要提神，动态强度。湿度低时加强开大，湿度高时中档。
            if (data->humidity < 40.0f) {
                level = MODE_HIGH;
            } else if (data->humidity < 60.0f) {
                level = MODE_MED;
            } else {
                level = MODE_LOW;
            }
            break;
            
        case SCENE_RELAX:
            // 休闲模式：平缓中等浓度。根据温度微调
            if (data->temperature > 26.0f) {
                level = MODE_MED;
            } else {
                level = MODE_LOW;
            }
            break;
    }
    
    return level;
}
