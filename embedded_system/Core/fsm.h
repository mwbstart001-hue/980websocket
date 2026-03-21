#ifndef __FSM_H
#define __FSM_H

typedef enum {
    STATE_IDLE,      // 休眠节能
    STATE_WORKING,   // 正常喷雾
    STATE_ADMIN,     // 管理员模式
    STATE_FAULT      // 故障/温差过大
} SystemState_t;

void FSM_Init(void);
void FSM_Tick(void);

#endif
