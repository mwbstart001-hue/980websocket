#include "timer_manager.h"
#include "../Core/logger.h"

TimerState_t g_WorkTimer;

void Timer_Init(uint32_t total_sec) {
    g_WorkTimer.remaining_seconds = total_sec;
    g_WorkTimer.is_running = 1;
    Log_Info("Work Timer Started: %d seconds remaining", total_sec);
}

void Timer_Tick_1s(void) {
    if (g_WorkTimer.is_running && g_WorkTimer.remaining_seconds > 0) {
        g_WorkTimer.remaining_seconds--;
        if (g_WorkTimer.remaining_seconds % 60 == 0) {
            Log_Info("Timer Update: %d mins left", g_WorkTimer.remaining_seconds / 60);
        }
    } else if (g_WorkTimer.remaining_seconds == 0) {
        g_WorkTimer.is_running = 0;
        Log_Warn("Work Session Ended.");
    }
}

uint32_t Timer_GetRemaining(void) {
    return g_WorkTimer.remaining_seconds;
}
