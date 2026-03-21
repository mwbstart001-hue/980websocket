#include "input.h"
#include "../App/admin_menu.h"
#include "../Core/logger.h"

static uint32_t combo_counter = 0;
const uint32_t COMBO_TIMEOUT = 30; // 模拟 3秒 (假设 100ms 调用一次)

// 模拟读取物理按键状态
static uint8_t Read_KeyA() { return 1; } // 假设按下
static uint8_t Read_KeyB() { return 1; } // 假设按下

void Input_Init(void) {
    Log_Info("Input Keys Initialized");
}

void Input_Process_Scan(void) {
    if (Read_KeyA() && Read_KeyB()) {
        combo_counter++;
        if (combo_counter == COMBO_TIMEOUT) {
            Log_Warn("COMBO KEY DETECTED! Switching Role...");
            Admin_SwitchRole(!g_Config.current_role);
        }
    } else {
        combo_counter = 0;
    }
}
