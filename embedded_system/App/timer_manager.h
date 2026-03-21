#ifndef __TIMER_MANAGER_H
#define __TIMER_MANAGER_H

#include <stdint.h>

typedef struct {
    uint32_t remaining_seconds;
    uint8_t is_running;
} TimerState_t;

extern TimerState_t g_WorkTimer;

void Timer_Init(uint32_t total_sec);
void Timer_Tick_1s(void); // 由 TIM2 中断调用
uint32_t Timer_GetRemaining(void);

#endif
