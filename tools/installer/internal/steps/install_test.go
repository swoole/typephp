package steps

import (
	"context"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/system"
)

func fakeAptEnv(t *testing.T, pkgs []string, aptScript string) string {
	t.Helper()
	bin := t.TempDir()
	dpkg := "#!/bin/sh\nprintf '%s\\n' " + strings.Join(pkgs, " ") + "\n"
	if err := os.WriteFile(filepath.Join(bin, "dpkg-query"), []byte(dpkg), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(bin, "apt-get"), []byte(aptScript), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	return bin
}

func aptTestConfig() (config.Config, system.Info) {
	cfg := config.Load()
	cfg.NoSudo = true
	info := system.Detect()
	info.PkgManager = "apt-get"
	return cfg, info
}

func TestSystemDepsSkipsAptUpdateWhenAllInstalled(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("apt-get only on linux")
	}
	cfg, info := aptTestConfig()
	pkgs := PendingPackages(PackagePlanWithInstalled(cfg, info, string(SystemDeps), nil))
	if len(pkgs) == 0 {
		t.Fatal("expected planned system packages")
	}
	marker := filepath.Join(t.TempDir(), "apt-invoked")
	fakeAptEnv(t, pkgs, "#!/bin/sh\necho \"$@\" > "+marker+"\nexit 1\n")

	r, lines := collectRunner(info, cfg)
	if err := installSystemDeps(context.Background(), r); err != nil {
		t.Fatalf("installSystemDeps: %v", err)
	}
	if _, err := os.Stat(marker); !os.IsNotExist(err) {
		t.Fatalf("apt-get should not run when all packages are installed: %s", strings.Join(*lines, "\n"))
	}
}

func TestSystemDepsRefreshesWhenPackagesMissing(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("apt-get only on linux")
	}
	cfg, info := aptTestConfig()
	marker := filepath.Join(t.TempDir(), "apt-calls")
	fakeAptEnv(t, nil, "#!/bin/sh\necho \"$@\" >> "+marker+"\n")

	r, _ := collectRunner(info, cfg)
	if err := installSystemDeps(context.Background(), r); err != nil {
		t.Fatalf("installSystemDeps: %v", err)
	}
	data, err := os.ReadFile(marker)
	if err != nil {
		t.Fatalf("apt-get was not called: %v", err)
	}
	calls := strings.Split(strings.TrimSpace(string(data)), "\n")
	if len(calls) != 2 || !strings.HasPrefix(calls[0], "update") || !strings.HasPrefix(calls[1], "install") {
		t.Fatalf("expected apt-get update then install, got: %v", calls)
	}
}

func TestBuildconfRunsBeforeConfigureForSwoole(t *testing.T) {
	cfg := config.Load()
	cfg.DryRun = true
	cfg.SwooleEnabled = true
	cfg.PHPVersion = "8.5"
	info := system.Detect()
	r, lines := collectRunner(info, cfg)
	if err := Install(context.Background(), r, LibPHP); err != nil {
		t.Fatalf("Install(LibPHP): %v", err)
	}
	joined := strings.Join(*lines, "\n")
	bc := strings.Index(joined, "./buildconf --force")
	cf := strings.Index(joined, "./configure --prefix=")
	if bc < 0 || cf < 0 || bc > cf {
		t.Fatalf("expected buildconf before configure:\n%s", joined)
	}
	for _, invalid := range []string{"--enable-hash", "--enable-opcache", "--enable-swoole-sockets", "--with-pdo "} {
		if strings.Contains(joined, invalid) {
			t.Fatalf("invalid configure flag in command: %s\n%s", invalid, joined)
		}
	}
}

func TestSwoolePgsqlOmitsPdoPgsqlConfigureFlag(t *testing.T) {
	cfg := config.Load()
	cfg.DryRun = true
	cfg.SwooleEnabled = true
	cfg.PHPVersion = "8.5"
	cfg.SwooleOptions = []string{"--enable-swoole-pgsql"}
	info := system.Detect()
	r, lines := collectRunner(info, cfg)
	if err := Install(context.Background(), r, LibPHP); err != nil {
		t.Fatalf("Install(LibPHP): %v", err)
	}
	joined := strings.Join(*lines, "\n")
	if !strings.Contains(joined, "--enable-swoole-pgsql") {
		t.Fatalf("expected swoole pgsql hook flag: %s", joined)
	}
	if strings.Contains(joined, "--with-pdo-pgsql") {
		t.Fatalf("pdo_pgsql conflicts with swoole pgsql hook: %s", joined)
	}
}

func TestPECLDynamicExtensionUsesSelfBuiltPHPConfig(t *testing.T) {
	cfg := config.Load()
	cfg.DryRun = true
	cfg.PHPVersion = "8.5"
	cfg.SwooleEnabled = false
	info := system.Detect()
	r, lines := collectRunner(info, cfg)
	if err := installDynamicExtension(context.Background(), r, "redis"); err != nil {
		t.Fatalf("installDynamicExtension: %v", err)
	}
	joined := strings.Join(*lines, "\n")
	phpBin := filepath.Join(cfg.InstallDir, "php-8.5", "bin")
	want := []string{
		filepath.Join(phpBin, "phpize"),
		"--with-php-config=" + filepath.Join(phpBin, "php-config"),
		"make -j",
		"make install",
	}
	for _, s := range want {
		if !strings.Contains(joined, s) {
			t.Errorf("expected command containing %q, got:\n%s", s, joined)
		}
	}
	if strings.Contains(joined, "pecl install") {
		t.Fatalf("should not invoke pecl install: %s", joined)
	}
}

func TestInstallTPCUsesRepoRootAndSelfBuiltPHP(t *testing.T) {
	cfg := config.Load()
	cfg.DryRun = true
	cfg.PHPVersion = "8.5"
	info := system.Detect()
	r, lines := collectRunner(info, cfg)
	if err := installTPC(context.Background(), r); err != nil {
		t.Fatalf("installTPC: %v", err)
	}
	joined := strings.Join(*lines, "\n")
	php := filepath.Join(cfg.InstallDir, "php-8.5", "bin", "php")
	composer := filepath.Join(cfg.InstallDir, "src", "composer.phar")
	phpxEnv := "PHPX_HOME=" + filepath.Join(cfg.InstallDir, "src", "phpx")
	if !strings.Contains(joined, phpxEnv+" "+php+" "+composer+" install --no-dev") {
		t.Fatalf("expected Composer install before tpc build: %s", joined)
	}
	if !strings.Contains(joined, phpxEnv+" "+php+" bin/tpc.php project.yml") {
		t.Fatalf("expected PHPX_HOME and self-built PHP at repo root: %s", joined)
	}
	if strings.Contains(joined, "/compiler/bin/tpc.php") {
		t.Fatalf("typephp repo root is the compiler itself: %s", joined)
	}
}

func TestPHPSkipsWhenAlreadyBuilt(t *testing.T) {
	base := t.TempDir()
	cfg := config.Load()
	cfg.InstallDir = base
	cfg.PHPVersion = "8.5"
	cfg.DryRun = true
	cfg.SwooleEnabled = false
	info := system.Detect()
	info.OS = "linux"
	r, lines := collectRunner(info, cfg)
	prefix := filepath.Join(base, "php-8.5")
	for _, sub := range []string{"bin", "lib"} {
		if err := os.MkdirAll(filepath.Join(prefix, sub), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	phpBin := filepath.Join(prefix, "bin", "php")
	libphp := filepath.Join(prefix, "lib", "libphp.so")
	for _, p := range []string{phpBin, libphp} {
		if err := os.WriteFile(p, []byte("binary"), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := installLibPHP(context.Background(), r); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(*lines, "\n")
	if !strings.Contains(joined, "跳过重新编译") || strings.Contains(joined, "./configure") {
		t.Fatalf("existing PHP should skip rebuild: %s", joined)
	}
	// 删除产物后应重新编译。
	if err := os.Remove(phpBin); err != nil {
		t.Fatal(err)
	}
	r, lines = collectRunner(info, cfg)
	if err := installLibPHP(context.Background(), r); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*lines, "\n"), "./configure") {
		t.Fatal("missing PHP artifact should trigger rebuild")
	}
}

func TestPHPXSkipsWhenAlreadyBuilt(t *testing.T) {
	base := t.TempDir()
	cfg := config.Load()
	cfg.InstallDir = base
	cfg.PHPVersion = "8.5"
	cfg.DryRun = true
	info := system.Detect()
	info.OS = "linux"
	r, lines := collectRunner(info, cfg)
	phpxLib := filepath.Join(base, "src", "phpx", "lib", "libphpx.so")
	if err := os.MkdirAll(filepath.Dir(phpxLib), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(phpxLib, []byte("binary"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := installLibPHPX(context.Background(), r); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*lines, "\n"), "跳过重新编译") {
		t.Fatal("existing libphpx should skip rebuild")
	}
	if err := os.Remove(phpxLib); err != nil {
		t.Fatal(err)
	}
	r, lines = collectRunner(info, cfg)
	if err := installLibPHPX(context.Background(), r); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*lines, "\n"), "cmake") {
		t.Fatal("missing libphpx should trigger rebuild")
	}
}

func TestExtensionSkipsWhenSoExists(t *testing.T) {
	base := t.TempDir()
	cfg := config.Load()
	cfg.InstallDir = base
	cfg.PHPVersion = "8.5"
	cfg.DryRun = true
	info := system.Detect()
	info.OS = "linux"
	extDir := filepath.Join(base, "ext")
	if err := os.MkdirAll(extDir, 0o755); err != nil {
		t.Fatal(err)
	}
	bin := filepath.Join(base, "php-8.5", "bin")
	if err := os.MkdirAll(bin, 0o755); err != nil {
		t.Fatal(err)
	}
	script := "#!/bin/sh\necho '" + extDir + "'\n"
	if err := os.WriteFile(filepath.Join(bin, "php-config"), []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	so := filepath.Join(extDir, "redis.so")
	if err := os.WriteFile(so, []byte("binary"), 0o755); err != nil {
		t.Fatal(err)
	}
	r, lines := collectRunner(info, cfg)
	if err := installDynamicExtension(context.Background(), r, "redis"); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*lines, "\n"), "跳过编译") || strings.Contains(strings.Join(*lines, "\n"), "phpize") {
		t.Fatalf("existing .so should skip extension build: %s", strings.Join(*lines, "\n"))
	}
	if err := os.Remove(so); err != nil {
		t.Fatal(err)
	}
	r, lines = collectRunner(info, cfg)
	if err := installDynamicExtension(context.Background(), r, "redis"); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*lines, "\n"), "phpize") {
		t.Fatal("missing .so should trigger extension build")
	}
}

func TestDarwinConfigureEnvIncludesHomebrewLibs(t *testing.T) {
	bin := t.TempDir()
	prefix := t.TempDir()
	script := "#!/bin/sh\necho '" + prefix + "'\n"
	if err := os.WriteFile(filepath.Join(bin, "brew"), []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	for _, dir := range []string{"libpq", "icu4c@79", "libxslt"} {
		if err := os.MkdirAll(filepath.Join(prefix, "opt", dir, "lib", "pkgconfig"), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	cfg := config.Load()
	r, _ := collectRunner(system.Detect(), cfg)
	env := strings.Join(darwinConfigureEnv(r), "\n")
	for _, want := range []string{
		"PKG_CONFIG_PATH=" + prefix + "/lib/pkgconfig",
		prefix + "/opt/libpq/lib/pkgconfig",
		prefix + "/opt/icu4c@79/lib/pkgconfig",
		"-I" + prefix + "/opt/libpq/include",
		"-L" + prefix + "/opt/libpq/lib",
		"PATH=" + prefix + "/opt/libpq/bin:",
	} {
		if !strings.Contains(env, want) {
			t.Fatalf("darwin configure env missing %q:\n%s", want, env)
		}
	}
}

func TestAppendINIDeduplicates(t *testing.T) {
	base := t.TempDir()
	cfg := config.Load()
	cfg.InstallDir = base
	cfg.PHPVersion = "8.5"
	cfg.DryRun = true
	scanDir := filepath.Join(base, "etc", "php", "conf.d")
	bin := filepath.Join(base, "php-8.5", "bin")
	if err := os.MkdirAll(bin, 0o755); err != nil {
		t.Fatal(err)
	}
	phpConfig := "#!/bin/sh\necho '--with-config-file-scan-dir=" + scanDir + "'\n"
	if err := os.WriteFile(filepath.Join(bin, "php-config"), []byte(phpConfig), 0o755); err != nil {
		t.Fatal(err)
	}
	r := NewRunner(cfg, system.Detect(), nil)
	ctx := context.Background()
	for i := 0; i < 2; i++ {
		if err := appendINI(ctx, r, PHPExt, []string{"; enabled by tpi (dynamic extensions)", "extension=redis.so"}); err != nil {
			t.Fatal(err)
		}
	}
	if err := appendINI(ctx, r, PHPy, []string{"; enabled by tpi (phpy)", "extension=phpy.so"}); err != nil {
		t.Fatal(err)
	}
	data, err := os.ReadFile(filepath.Join(scanDir, "tpi-extensions.ini"))
	if err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(string(data)), "\n")
	if len(lines) != 4 {
		t.Fatalf("expected 4 deduplicated ini lines, got %d:\n%s", len(lines), string(data))
	}
}
