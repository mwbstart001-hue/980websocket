#ifndef __SENSOR_H
#define __SENSOR_H

#include <stdint.h>

typedef struct {
    float temperature;
    float humidity;
    uint8_t person_detected;
} SensorData_t;

void Sensor_Init(void);
void Sensor_Read(SensorData_t* data);

#endif
