package steps

import (
	"testing"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/system"
)

func hasPackage(rows []PackageStatus, name string) bool {
	for _, r := range rows {
		if r.Name == name {
			return true
		}
	}
	return false
}

func TestPackagePlanReactsToSelections(t *testing.T) {
	cfg := config.Load()
	cfg.DryRun = true
	info := system.Info{OS: "linux", Arch: "x64", PkgManager: "apt-get"}

	base := PackagePlan(cfg, info, string(SystemDeps))
	if hasPackage(base, "libbrotli-dev") || hasPackage(base, "libmagickwand-dev") {
		t.Fatal("optional packages should not be in base plan")
	}
	if !hasPackage(base, "libpq-dev") {
		t.Fatal("pdo_pgsql needs libpq-dev in base plan")
	}
	for _, forbidden := range []string{"default-libmysqlclient-dev", "libmpdec-dev", "libffi-dev", "libreadline-dev", "libc-ares-dev"} {
		if hasPackage(base, forbidden) {
			t.Fatalf("%s must not be a system dependency", forbidden)
		}
	}
	for _, forbidden := range []string{"cmake", "bison", "re2c", "gcc", "clang", "build-essential", "php-pear", "php-dev"} {
		if hasPackage(base, forbidden) {
			t.Fatalf("tool/system-php package %s must not appear in system libraries", forbidden)
		}
	}

	cfg.SwooleOptions = []string{"--enable-brotli", "--enable-zstd", "--enable-cares"}
	cfg.DynamicExtensions = []string{"imagick", "ffi", "readline"}
	plan := PackagePlan(cfg, info, string(SystemDeps))
	for _, want := range []string{"libbrotli-dev", "libzstd-dev", "libc-ares-dev", "libmagickwand-dev", "libffi-dev", "libreadline-dev"} {
		if !hasPackage(plan, want) {
			t.Fatalf("expected %s in plan after selection", want)
		}
	}
	for _, p := range plan {
		if p.Installed {
			t.Fatal("DryRun should report all packages pending")
		}
	}
}

func TestCompilerPlan(t *testing.T) {
	cfg := config.Load()
	cfg.DryRun = true
	info := system.Info{OS: "linux", Arch: "x64", PkgManager: "apt-get"}
	plan := PackagePlan(cfg, info, string(Compiler))
	for _, want := range []string{"gcc", "g++", "clang", "cmake", "make", "pkg-config", "autoconf", "bison", "re2c"} {
		if !hasPackage(plan, want) {
			t.Fatalf("missing compiler package %s", want)
		}
	}
}

func BenchmarkPackagePlan(b *testing.B) {
	cfg := config.Load()
	info := system.Detect()
	b.ResetTimer()
	for i := 0; i < b.N; i++ {
		_ = PackagePlan(cfg, info, string(SystemDeps))
	}
}
