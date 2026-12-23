package config

import (
	"os"
	"strings"
	"testing"
)

func TestProxyEnvDefaultAndSavedOverride(t *testing.T) {
	// 隔离用户真实配置目录，避免测试覆盖/删除 ~/.config/tpi/config.json。
	t.Setenv("XDG_CONFIG_HOME", t.TempDir())
	for _, k := range []string{"TPI_PROXY", "HTTPS_PROXY", "https_proxy", "TPI_PREFIX", "TPI_INSTALL_DIR"} {
		t.Setenv(k, "")
	}
	t.Setenv("https_proxy", "http://env-proxy:8080")

	cfg := Load()
	if cfg.Proxy != "http://env-proxy:8080" {
		t.Fatalf("expected https_proxy default, got %q", cfg.Proxy)
	}

	prefix := "/opt/typephp-test"
	cfg.InstallDir = prefix
	cfg.Proxy = "http://saved-proxy:3128"
	cfg.Jobs = 3
	cfg.ZTS = true
	if err := Save(cfg, []string{"system-deps", "libphp"}); err != nil {
		t.Fatalf("Save failed: %v", err)
	}
	defer os.Remove(ConfigPathOrEmpty())

	sc, err := LoadSaved()
	if err != nil {
		t.Fatalf("LoadSaved failed: %v", err)
	}
	cfg2 := Load()
	cfg2.ApplySaved(sc)
	if cfg2.Proxy != "http://saved-proxy:3128" || cfg2.InstallDir != prefix || cfg2.Jobs != 3 || !cfg2.ZTS {
		t.Fatalf("saved config did not override env: %+v", cfg2)
	}
	if len(sc.Selected) != 2 || sc.Selected[0] != "system-deps" {
		t.Fatalf("unexpected selected: %v", sc.Selected)
	}

	// 显式清空代理应覆盖 env。
	cfg.Proxy = ""
	if err := Save(cfg, []string{}); err != nil {
		t.Fatal(err)
	}
	sc, _ = LoadSaved()
	cfg3 := Load()
	cfg3.ApplySaved(sc)
	if cfg3.Proxy != "" {
		t.Fatalf("explicit empty proxy should override env, got %q", cfg3.Proxy)
	}
}

func ConfigPathOrEmpty() string {
	p, err := ConfigPath()
	if err != nil {
		return ""
	}
	return p
}

func TestExtensionGroups(t *testing.T) {
	static := map[string]bool{}
	for _, e := range DefaultStaticExtensions {
		static[e.Name] = true
	}
	dynamic := map[string]bool{}
	for _, d := range DefaultDynamicExtensions {
		dynamic[d.Name] = true
	}
	for _, name := range []string{"pdo_mysql", "mysqli", "pdo_pgsql"} {
		if !static[name] || dynamic[name] {
			t.Fatalf("%s should be static only", name)
		}
	}
	for _, name := range []string{"ftp", "shmop", "sysvshm", "sysvmsg", "gettext", "sysvsem", "gmp", "xsl", "sqlite3", "pcntl"} {
		if static[name] || !dynamic[name] {
			t.Fatalf("%s should be dynamic only", name)
		}
	}
}

func TestOpcacheVersionBehavior(t *testing.T) {
	st84 := StaticExtensionsForVersion("8.4")
	dy84 := DynamicExtensionsForVersion("8.4")
	if containsString(st84, "opcache") || !containsDynamic(dy84, "opcache") {
		t.Fatal("PHP 8.4: opcache should be dynamic only")
	}
	for _, v := range []string{"8.5", "8.6"} {
		st := StaticExtensionsForVersion(v)
		dy := DynamicExtensionsForVersion(v)
		if !containsString(st, "opcache") || containsDynamic(dy, "opcache") {
			t.Fatalf("PHP %s: opcache should be static only", v)
		}
	}
}

func TestSwoolePgsqlDisablesPdoPgsql(t *testing.T) {
	cfg := Load()
	cfg.PHPVersion = "8.5"
	if !containsString(StaticExtensionsForConfig(cfg), "pdo_pgsql") {
		t.Fatal("pdo_pgsql should be static by default")
	}
	cfg.SwooleOptions = []string{"--enable-swoole-pgsql"}
	if containsString(StaticExtensionsForConfig(cfg), "pdo_pgsql") {
		t.Fatal("pdo_pgsql should be removed when --enable-swoole-pgsql is enabled")
	}
	for _, name := range StaticExtensionNamesForConfig(cfg) {
		if name == "pdo_pgsql" {
			t.Fatal("TUI static extension list should omit pdo_pgsql")
		}
	}
}

func TestStaticFlagsUseValidConfigureOptions(t *testing.T) {
	flags := map[string]bool{}
	for _, f := range StaticFlags() {
		flags[f] = true
	}
	for _, invalid := range []string{
		"--enable-ctype", "--enable-fileinfo", "--enable-filter", "--enable-hash",
		"--enable-iconv", "--enable-json", "--enable-posix", "--enable-session",
		"--enable-simplexml", "--enable-tokenizer", "--enable-xml", "--enable-xmlreader",
		"--enable-xmlwriter", "--enable-sodium", "--with-pdo", "--with-pdo-sqlite",
		"--enable-opcache",
	} {
		if flags[invalid] {
			t.Fatalf("invalid PHP 8.5 configure flag still present: %s", invalid)
		}
	}
	for _, valid := range []string{"--enable-bcmath", "--enable-mbstring", "--with-sodium", "--with-pdo-mysql=mysqlnd", "--with-openssl"} {
		if !flags[valid] {
			t.Fatalf("expected configure flag missing: %s", valid)
		}
	}
}

func TestApplySavedFiltersObsoleteSwooleFlags(t *testing.T) {
	cfg := Load()
	sc := SavedConfig{SwooleOptions: []string{"--enable-swoole-curl", "--enable-swoole-sockets", "--enable-opcache"}}
	cfg.ApplySaved(sc)
	if len(cfg.SwooleOptions) != 1 || cfg.SwooleOptions[0] != "--enable-swoole-curl" {
		t.Fatalf("obsolete swoole flags not filtered: %v", cfg.SwooleOptions)
	}
}

func TestIOUringDisabledOnDarwin(t *testing.T) {
	for _, o := range SwooleOptionsForOS("darwin") {
		if o.Flag == "--enable-iouring" {
			t.Fatal("io_uring is Linux-only and must be hidden on macOS")
		}
	}
	cfg := Load()
	cfg.SwooleEnabled = true
	cfg.SwooleOptions = []string{"--enable-swoole-curl", "--enable-iouring"}
	if got := strings.Join(ConfigureArgs(cfg, "darwin"), " "); strings.Contains(got, "--enable-iouring") {
		t.Fatalf("darwin configure must not include --enable-iouring: %s", got)
	}
	if got := strings.Join(ConfigureArgs(cfg, "linux"), " "); !strings.Contains(got, "--enable-iouring") {
		t.Fatalf("linux configure should include --enable-iouring: %s", got)
	}
}

func TestPkgProxySavedOverride(t *testing.T) {
	t.Setenv("XDG_CONFIG_HOME", t.TempDir())
	cfg := Load()
	if cfg.PkgProxy {
		t.Fatal("Linux default should not proxy apt")
	}
	cfg.PkgProxy = true
	if err := Save(cfg, nil); err != nil {
		t.Fatal(err)
	}
	sc, err := LoadSaved()
	if err != nil {
		t.Fatal(err)
	}
	cfg2 := Load()
	cfg2.ApplySaved(sc)
	if !cfg2.PkgProxy {
		t.Fatal("saved pkg_proxy=true should override default")
	}
	cfg.PkgProxy = false
	if err := Save(cfg, nil); err != nil {
		t.Fatal(err)
	}
	sc, _ = LoadSaved()
	cfg3 := Load()
	cfg3.ApplySaved(sc)
	if cfg3.PkgProxy {
		t.Fatal("explicit pkg_proxy=false should be persisted")
	}
}

func containsString(list []StaticExtension, name string) bool {
	for _, e := range list {
		if e.Name == name {
			return true
		}
	}
	return false
}

func containsDynamic(list []DynamicExtension, name string) bool {
	for _, e := range list {
		if e.Name == name {
			return true
		}
	}
	return false
}

func TestMovedExtensions(t *testing.T) {
	st := StaticExtensionsForVersion("8.5")
	dy := DynamicExtensionsForVersion("8.5")
	for _, name := range []string{"readline", "bz2", "intl", "exif", "gd", "freetype", "jpeg", "webp"} {
		if containsString(st, name) {
			t.Fatalf("%s should not be static", name)
		}
	}
	for _, name := range []string{"readline", "bz2", "intl", "exif", "gd"} {
		if !containsDynamic(dy, name) {
			t.Fatalf("%s should be dynamic", name)
		}
	}
}

func TestSwooleOptionsDefaults(t *testing.T) {
	byFlag := map[string]SwooleOption{}
	for _, o := range SwooleOptions {
		byFlag[o.Flag] = o
	}
	for _, removed := range []string{"--enable-http2", "--enable-swoole-json", "--enable-swoole-sockets"} {
		if _, ok := byFlag[removed]; ok {
			t.Fatalf("%s should be removed (built-in default)", removed)
		}
	}
	if !byFlag["--enable-swoole-curl"].DefaultOn {
		t.Fatal("--enable-swoole-curl should be default on")
	}
	for _, off := range []string{"--enable-iouring", "--enable-cares"} {
		if byFlag[off].DefaultOn {
			t.Fatalf("%s should stay default off", off)
		}
	}
	if byFlag["--enable-cares"].RequirePkg != "cares" {
		t.Fatal("--enable-cares must require cares package group")
	}
}
