#include "oled.h"
#include "../Core/logger.h"
#include <unistd.h>

void OLED_Init(void) {
    Log_Info("OLED Initialized: 128x64 SSD1306");
}

void OLED_ShowAnimation(void) {
    Log_Warn("Showing Boot Animation...");
    // 模拟动画帧刷新
    for(int i=0; i<5; i++) {
        Log_Info("Frame %d: Loading...", i);
    }
}

void OLED_ShowMainScreen(float t, float h, uint32_t rem_sec, uint8_t role, uint8_t scene) {
    const char* scenes[] = {"SLEEP", "WORK", "RELAX"};
    static uint8_t page = 0;
    
    // 模拟每隔一段时间交替显示信息 
    if (page == 0) {
        Log_Info("OLED [Page 1]: T=%.1f C, H=%.1f%%, Role=%s", t, h, role ? "ADMIN" : "USER");
    } else {
        Log_Info("OLED [Page 2]: Mode=%s, Time Left=%ds", scenes[scene], rem_sec);
    }
    
    page = (page + 1) % 2; // 0/1 交替翻页
}
