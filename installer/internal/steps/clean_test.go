package steps

import (
	"os"
	"path/filepath"
	"testing"

	"github.com/swoole/typephp/installer/internal/config"
)

func TestCleanPHPBuildAndSelectedSources(t *testing.T) {
	base := t.TempDir()
	cfg := config.Load()
	cfg.InstallDir = base
	cfg.PHPVersion = "8.5"

	phpDir := filepath.Join(base, "php-8.5")
	srcDir := filepath.Join(base, "src")
	for _, dir := range []string{
		filepath.Join(phpDir, "bin"),
		filepath.Join(srcDir, "php-src"),
		filepath.Join(srcDir, "swoole-src"),
		filepath.Join(srcDir, "phpx"),
		filepath.Join(srcDir, "typephp"),
	} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	for _, f := range []string{
		filepath.Join(phpDir, "bin", "php"),
		filepath.Join(srcDir, "php-src.tar.gz"),
		filepath.Join(srcDir, "php-src.tar.gz.sha256"),
		filepath.Join(srcDir, "swoole-src.tar.gz"),
		filepath.Join(srcDir, "phpx.tar.gz"),
		filepath.Join(srcDir, "composer.phar"),
	} {
		if err := os.WriteFile(f, []byte("x"), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	dir, err := CleanPHPBuild(cfg)
	if err != nil {
		t.Fatal(err)
	}
	if dir != phpDir {
		t.Fatalf("unexpected php dir: %s", dir)
	}
	if _, err := os.Stat(phpDir); !os.IsNotExist(err) {
		t.Fatal("PHP build dir should be deleted")
	}

	removed, err := CleanSourcesNamed(cfg, []string{"php"})
	if err != nil {
		t.Fatal(err)
	}
	if len(removed) != 3 {
		t.Fatalf("expected 3 removed entries (dir, tar.gz, sha256), got %v", removed)
	}
	for _, name := range []string{"php-src", "php-src.tar.gz", "php-src.tar.gz.sha256"} {
		if _, err := os.Stat(filepath.Join(srcDir, name)); !os.IsNotExist(err) {
			t.Fatalf("%s should be deleted", name)
		}
	}
	for _, name := range []string{"swoole-src", "swoole-src.tar.gz", "phpx", "phpx.tar.gz", "typephp", "composer.phar"} {
		if _, err := os.Stat(filepath.Join(srcDir, name)); err != nil {
			t.Fatalf("%s should be kept: %v", name, err)
		}
	}
}
