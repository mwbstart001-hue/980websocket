#ifndef __ACTUATOR_H
#define __ACTUATOR_H

#include <stdint.h>

typedef enum {
    MODE_OFF,
    MODE_LOW,
    MODE_MED,
    MODE_HIGH
} MistLevel_t;

void Actuator_Init(void);
void Actuator_SetMist(MistLevel_t level);
void Actuator_SetLED(uint8_t state);

#endif
