#include "sensor.h"
#include "../Core/logger.h"
#include <stdlib.h>

void Sensor_Init(void) {
    Log_Info("Sensors Initialized: DHT11, PIR");
}

void Sensor_Read(SensorData_t* data) {
    // 模拟 DHT11 采集
    data->temperature = 24.5f + (rand() % 10) / 10.0f;
    data->humidity = 60.0f + (rand() % 5);
    
    // 模拟 PIR 人体感应
    data->person_detected = rand() % 2; 

    Log_Info("Sensor Data: T=%.1f C, H=%.1f%%, Person=%d", 
             data->temperature, data->humidity, data->person_detected);
}
