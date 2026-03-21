#ifndef __OLED_H
#define __OLED_H

#include <stdint.h>

void OLED_Init(void);
void OLED_DisplayBuffer(const uint8_t* buff);
void OLED_ShowAnimation(void);
void OLED_ShowMainScreen(float t, float h, uint32_t rem_sec, uint8_t role, uint8_t scene);

#endif
