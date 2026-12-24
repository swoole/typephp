package logfile

import (
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"time"
)

const maxSize = 4 << 20 // 4 MiB

// Logger 将用户操作与安装命令追加写入 ~/.config/tpi/tpi.log。
// 使用指针与互斥锁，可安全用于按值传递的 Bubble Tea Model。
type Logger struct {
	mu   sync.Mutex
	file *os.File
	path string
}

// Open 打开日志文件；失败时返回 nil，不影响安装器正常运行。
func Open() *Logger {
	dir, err := os.UserConfigDir()
	if err != nil {
		return nil
	}
	dir = filepath.Join(dir, "tpi")
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return nil
	}
	path := filepath.Join(dir, "tpi.log")
	l := &Logger{path: path}
	if info, err := os.Stat(path); err == nil && info.Size() > maxSize {
		// 日志过大时保留最近记录，避免无限增长。
		_ = os.WriteFile(path, nil, 0o600)
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		return nil
	}
	l.file = f
	return l
}

// Path 返回日志文件路径。
func (l *Logger) Path() string {
	if l == nil {
		return ""
	}
	return l.path
}

// Printf 写入一行带时间戳的日志。
func (l *Logger) Printf(category, format string, args ...any) {
	if l == nil || l.file == nil {
		return
	}
	line := fmt.Sprintf("%s [%s] %s\n", time.Now().Format("2006-01-02 15:04:05"), category, fmt.Sprintf(format, args...))
	l.mu.Lock()
	defer l.mu.Unlock()
	_, _ = l.file.WriteString(line)
}

// Close 关闭日志文件。
func (l *Logger) Close() {
	if l == nil || l.file == nil {
		return
	}
	l.mu.Lock()
	defer l.mu.Unlock()
	_ = l.file.Close()
	l.file = nil
}
