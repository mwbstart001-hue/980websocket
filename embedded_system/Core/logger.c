#include "logger.h"
#include <stdarg.h>
#include <string.h>

static LogRingBuffer_t logRB;

void Logger_Init(void) {
    memset(&logRB, 0, sizeof(LogRingBuffer_t));
}

static void Log_Push(const char* level, const char* fmt, va_list args) {
    char temp[128];
    int len = snprintf(temp, sizeof(temp), "[%s] ", level);
    len += vsnprintf(temp + len, sizeof(temp) - len, fmt, args);
    strcat(temp, "\r\n");
    len += 2;

    for (int i = 0; i < len; i++) {
        if (logRB.count < LOG_BUFFER_SIZE) {
            logRB.buffer[logRB.head] = temp[i];
            logRB.head = (logRB.head + 1) % LOG_BUFFER_SIZE;
            logRB.count++;
        }
    }
}

void Log_Info(const char* fmt, ...) {
    va_list args;
    va_start(args, fmt);
    Log_Push("INFO", fmt, args);
    va_end(args);
}

void Log_Warn(const char* fmt, ...) {
    va_list args;
    va_start(args, fmt);
    Log_Push("WARN", fmt, args);
    va_end(args);
}

void Log_Error(const char* fmt, ...) {
    va_list args;
    va_start(args, fmt);
    Log_Push("ERROR", fmt, args);
    va_end(args);
}

void Logger_Flush(void) {
    while (logRB.count > 0) {
        // 模拟输出到串口 (生产环境应调用 HAL_UART_Transmit)
        printf("%c", logRB.buffer[logRB.tail]); 
        logRB.tail = (logRB.tail + 1) % LOG_BUFFER_SIZE;
        logRB.count--;
    }
}
