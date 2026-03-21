#ifndef __ADMIN_MENU_H
#define __ADMIN_MENU_H

#include <stdint.h>

typedef struct {
    uint32_t mist_threshold;
    uint32_t sleep_delay;
    uint8_t current_role; // 0: User, 1: Admin
} SystemConfig_t;

extern SystemConfig_t g_Config;

void Admin_Init(void);
void Admin_AdjustParam(const char* key, uint32_t val);
void Admin_SwitchRole(uint8_t role);

#endif
