#include "actuator.h"
#include "../Core/logger.h"

void Actuator_Init(void) {
    Log_Info("Actuators Initialized: PWM Atomizer, LED Status");
}

void Actuator_SetMist(MistLevel_t level) {
    const char* levels[] = {"OFF", "LOW", "MED", "HIGH"};
    Log_Info("Atomizer Set to: %s", levels[level]);
    // 实际应调整 TIM PWM Duty Cycle
}

void Actuator_SetLED(uint8_t state) {
    Log_Info("Status LED: %s", state ? "ON" : "OFF");
}
