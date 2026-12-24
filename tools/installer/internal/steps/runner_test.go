package steps

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/system"
)

func collectRunner(info system.Info, cfg config.Config) (*Runner, *[]string) {
	var lines []string
	r := NewRunner(cfg, info, func(ev Event) {
		if ev.Line != "" {
			lines = append(lines, ev.Line)
		}
	})
	return r, &lines
}

// 编译步骤必须以普通用户执行，否则 sudo 无法解析 ./configure 等相对路径。
func TestBuildCommandsDoNotUseSudo(t *testing.T) {
	info := system.Detect()
	if !info.UseSudo || !info.HasTool("sudo") {
		t.Skip("requires non-root user with sudo")
	}
	cfg := config.Load()
	cfg.DryRun = true
	cfg.SwooleEnabled = false

	r, lines := collectRunner(info, cfg)
	if err := Install(context.Background(), r, LibPHP); err != nil {
		t.Fatalf("Install(LibPHP) dry-run: %v", err)
	}
	var sawConfigure, sawMakeInstall bool
	for _, line := range *lines {
		if strings.Contains(line, "./configure") {
			sawConfigure = true
			if strings.Contains(line, "sudo") {
				t.Fatalf("configure must not be wrapped in sudo: %s", line)
			}
		}
		if strings.Contains(line, "make install") {
			sawMakeInstall = true
			if !strings.Contains(line, "sudo -S -p") {
				t.Fatalf("make install must run with sudo: %s", line)
			}
		}
	}
	if !sawConfigure || !sawMakeInstall {
		t.Fatalf("missing commands: configure=%v make_install=%v", sawConfigure, sawMakeInstall)
	}
}

func TestCommandRunsRelativeConfigureDirectly(t *testing.T) {
	dir := t.TempDir()
	script := filepath.Join(dir, "configure")
	if err := os.WriteFile(script, []byte("#!/bin/sh\necho CONFIGURE_OK\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	cfg := config.Load()
	r, lines := collectRunner(system.Detect(), cfg)
	if err := r.Command(context.Background(), LibPHP, []string{"./configure", "--prefix=/tmp/x"}, dir); err != nil {
		t.Fatalf("Command(./configure): %v", err)
	}
	joined := strings.Join(*lines, "\n")
	if !strings.Contains(joined, "CONFIGURE_OK") {
		t.Fatalf("configure did not run: %s", joined)
	}
	if strings.Contains(joined, "sudo") {
		t.Fatalf("configure unexpectedly used sudo: %s", joined)
	}
}

func TestProxyEnvInjectedWithoutLeakingToLog(t *testing.T) {
	cfg := config.Load()
	cfg.Proxy = "http://user:secret@proxy.local:8080"
	info := system.Detect()
	info.UseSudo = false
	r, lines := collectRunner(info, cfg)
	if err := r.Command(context.Background(), SystemDeps, []string{"sh", "-c", "printf '%s %s' \"$HTTPS_PROXY\" \"$ALL_PROXY\""}, ""); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(*lines, "\n")
	if !strings.Contains(joined, cfg.Proxy+" "+cfg.Proxy) {
		t.Fatalf("proxy env not inherited by child: %s", joined)
	}
	for _, line := range *lines {
		if strings.HasPrefix(line, "$ ") && strings.Contains(line, "secret") {
			t.Fatalf("command log leaked proxy credentials: %s", line)
		}
	}
}

func TestPackageCommandRespectsPkgProxy(t *testing.T) {
	cfg := config.Load()
	cfg.Proxy = "http://proxy.local:8080"
	cfg.PkgProxy = false
	info := system.Detect()
	info.UseSudo = false
	probe := []string{"sh", "-c", "printf '%s' \"$HTTPS_PROXY\""}
	r, lines := collectRunner(info, cfg)
	if err := r.PackageCommand(context.Background(), SystemDeps, probe, "", nil); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(*lines, "\n")
	if strings.Contains(joined, cfg.Proxy) {
		t.Fatalf("PkgProxy=false should not proxy package manager: %s", joined)
	}
	// 源码下载/编译命令仍走代理。
	r, lines = collectRunner(info, cfg)
	if err := r.Command(context.Background(), LibPHP, probe, ""); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*lines, "\n"), cfg.Proxy) {
		t.Fatal("non-package commands should still use proxy")
	}
	cfg.PkgProxy = true
	r, lines = collectRunner(info, cfg)
	if err := r.PackageCommand(context.Background(), SystemDeps, probe, "", nil); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*lines, "\n"), cfg.Proxy) {
		t.Fatal("PkgProxy=true should proxy package manager")
	}
}

func TestSudoPreservesProxyEnv(t *testing.T) {
	bin := t.TempDir()
	marker := filepath.Join(bin, "sudo-args")
	script := "#!/bin/sh\nprintf '%s\\n' \"$@\" > " + marker + "\n"
	if err := os.WriteFile(filepath.Join(bin, "sudo"), []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	cfg := config.Load()
	cfg.Proxy = "http://user:secret@proxy.local:8080"
	info := system.Detect()
	info.UseSudo = true
	r, lines := collectRunner(info, cfg)
	if err := r.RootCommand(context.Background(), SystemDeps, []string{"apt-get", "update"}, ""); err != nil {
		t.Fatal(err)
	}
	data, err := os.ReadFile(marker)
	if err != nil {
		t.Fatal(err)
	}
	got := string(data)
	if !strings.Contains(got, "env") || !strings.Contains(got, "HTTPS_PROXY="+cfg.Proxy) || !strings.Contains(got, "ALL_PROXY="+cfg.Proxy) {
		t.Fatalf("sudo should preserve proxy env: %s", got)
	}
	for _, line := range *lines {
		if strings.HasPrefix(line, "$ ") && strings.Contains(line, "secret") {
			t.Fatalf("command log leaked proxy credentials: %s", line)
		}
	}
}

func TestRootCommandAndWriteFileUseSudo(t *testing.T) {
	info := system.Detect()
	if !info.UseSudo || !info.HasTool("sudo") {
		t.Skip("requires non-root user with sudo")
	}
	cfg := config.Load()
	cfg.DryRun = true
	r, lines := collectRunner(info, cfg)
	if err := r.RootCommand(context.Background(), LibPHP, []string{"make", "install"}, "/tmp"); err != nil {
		t.Fatal(err)
	}
	if err := r.RootWriteFile(context.Background(), PHPExt, "/tmp/tpi-extensions.ini", "extension=redis.so\n"); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(*lines, "\n")
	if !strings.Contains(joined, "sudo -S -p  make install") {
		t.Fatalf("RootCommand should use sudo: %s", joined)
	}
	if !strings.Contains(joined, "sudo -S -p  sh -c") {
		t.Fatalf("RootWriteFile should use sudo: %s", joined)
	}
}
