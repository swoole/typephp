package logstore

import (
	"path/filepath"
	"testing"
)

func TestStoreAppendReadAndInterleavedAccess(t *testing.T) {
	path := filepath.Join(t.TempDir(), "install.log")
	s, err := New(path)
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	for i := 0; i < 50; i++ {
		if _, err := s.AppendBatch([]string{"line a", "line b"}); err != nil {
			t.Fatal(err)
		}
	}
	if s.DiskLines() != 100 {
		t.Fatalf("expected 100 lines, got %d", s.DiskLines())
	}
	if got := s.Read(0, 3); len(got) != 3 || got[0] != "line a" || got[1] != "line b" || got[2] != "line a" {
		t.Fatalf("unexpected head: %v", got)
	}
	// 读取后追加应从文件末尾继续，不能覆盖旧内容。
	if _, err := s.AppendBatch([]string{"line tail"}); err != nil {
		t.Fatal(err)
	}
	if got := s.Read(100, 1); len(got) != 1 || got[0] != "line tail" {
		t.Fatalf("append after read failed: %v", got)
	}
	if got := s.Read(0, 1); len(got) != 1 || got[0] != "line a" {
		t.Fatalf("head corrupted after append: %v", got)
	}
}
