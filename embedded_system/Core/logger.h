#ifndef __LOGGER_H
#define __LOGGER_H

#include <stdint.h>
#include <stdio.h>

#define LOG_BUFFER_SIZE 1024
#define LOG_LEVEL_INFO  0
#define LOG_LEVEL_WARN  1
#define LOG_LEVEL_ERROR 2

typedef struct {
    uint8_t buffer[LOG_BUFFER_SIZE];
    uint32_t head;
    uint32_t tail;
    uint32_t count;
} LogRingBuffer_t;

void Logger_Init(void);
void Log_Info(const char* fmt, ...);
void Log_Warn(const char* fmt, ...);
void Log_Error(const char* fmt, ...);

// 由系统空闲任务或定时器溢出调用，异步刷新到串口
void Logger_Flush(void);

#endif
