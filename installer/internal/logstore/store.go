package logstore

import (
	"bufio"
	"io"
	"os"
	"sync"
)

// Store 将溢出的旧安装日志保存在磁盘，按行号随机读取。
// 使用指针与互斥锁，可安全用于按值传递的 Bubble Tea Model。
type Store struct {
	mu        sync.Mutex
	file      *os.File
	path      string
	diskLines int
}

// New 创建或截断磁盘日志文件（每次安装从新文件开始）。
func New(path string) (*Store, error) {
	f, err := os.Create(path)
	if err != nil {
		return nil, err
	}
	return &Store{file: f, path: path}, nil
}

// Path 返回日志文件路径。
func (s *Store) Path() string {
	if s == nil {
		return ""
	}
	return s.path
}

// AppendBatch 批量追加日志行并返回磁盘累计行数。
func (s *Store) AppendBatch(lines []string) (int, error) {
	if s == nil || s.file == nil || len(lines) == 0 {
		return s.DiskLines(), nil
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if _, err := s.file.Seek(0, io.SeekEnd); err != nil {
		return s.diskLines, err
	}
	w := bufio.NewWriter(s.file)
	for _, line := range lines {
		if _, err := w.WriteString(line); err != nil {
			return s.diskLines, err
		}
		if err := w.WriteByte('\n'); err != nil {
			return s.diskLines, err
		}
	}
	if err := w.Flush(); err != nil {
		return s.diskLines, err
	}
	s.diskLines += len(lines)
	return s.diskLines, nil
}

// DiskLines 返回已写入磁盘的行数。
func (s *Store) DiskLines() int {
	if s == nil {
		return 0
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.diskLines
}

// Read 从磁盘第 start 行起读取 count 行（start 从 0 开始）。
func (s *Store) Read(start, count int) []string {
	if s == nil || s.file == nil || start < 0 || count <= 0 {
		return nil
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if _, err := s.file.Seek(0, 0); err != nil {
		return nil
	}
	sc := bufio.NewScanner(s.file)
	sc.Buffer(make([]byte, 64*1024), 1024*1024)
	var out []string
	lineNo := 0
	for sc.Scan() {
		if lineNo >= start+count {
			break
		}
		if lineNo >= start {
			out = append(out, sc.Text())
		}
		lineNo++
	}
	return out
}

// Close 关闭磁盘文件。
func (s *Store) Close() {
	if s == nil || s.file == nil {
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	_ = s.file.Close()
	s.file = nil
}
