package logfile

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestLoggerAppendsAndRotates(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("XDG_CONFIG_HOME", dir)
	l := Open()
	if l == nil {
		t.Fatal("Open returned nil")
	}
	path := l.Path()
	if path != filepath.Join(dir, "tpi", "tpi.log") {
		t.Fatalf("unexpected log path: %s", path)
	}
	l.Printf("UI", "first %d", 1)
	l.Printf("STEP", "second %s", "cmd")
	l.Close()

	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	text := string(data)
	if !strings.Contains(text, "[UI] first 1") || !strings.Contains(text, "[STEP] second cmd") {
		t.Fatalf("missing log lines: %s", text)
	}
	if err := os.WriteFile(path, []byte(strings.Repeat("x", maxSize+1)), 0o600); err != nil {
		t.Fatal(err)
	}
	l = Open()
	if l == nil {
		t.Fatal("reopen failed")
	}
	l.Printf("UI", "after rotate")
	l.Close()
	data, err = os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(data), "xxxx") || !strings.Contains(string(data), "after rotate") {
		t.Fatal("oversized log should be rotated")
	}
}
