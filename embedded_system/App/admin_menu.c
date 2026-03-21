#include "admin_menu.h"
#include "../Core/logger.h"
#include <string.h>

SystemConfig_t g_Config;

void Admin_Init(void) {
    g_Config.mist_threshold = 50;
    g_Config.sleep_delay = 300;
    g_Config.current_role = 0;
    Log_Info("Admin Config Loaded: Role=USER");
}

void Admin_AdjustParam(const char* key, uint32_t val) {
    if (g_Config.current_role != 1) {
        Log_Error("Access Denied: Admin mode required!");
        return;
    }
    
    if (strcmp(key, "threshold") == 0) g_Config.mist_threshold = val;
    else if (strcmp(key, "delay") == 0) g_Config.sleep_delay = val;
    
    Log_Warn("Param Changed: %s -> %d", key, val);
}

void Admin_SwitchRole(uint8_t role) {
    g_Config.current_role = role;
    Log_Warn("Role Switched to: %s", role ? "ADMIN" : "USER");
}
