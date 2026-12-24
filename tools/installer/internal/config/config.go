package config

import (
	"encoding/json"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
)

// Version 由构建时 -ldflags -X 注入，默认 v0.0.1。
var Version = "v0.0.1"

// StaticExtension 是默认静态编译进 libphp.so 的扩展（复选框锁定选中）。
type StaticExtension struct {
	Name string
	Flag string
}

// DefaultStaticExtensions 是默认静态编译的常用扩展列表，用户不可取消。
// Flag 为空表示 PHP 8.5+ 已默认内置，无需向 configure 传入选项。
var DefaultStaticExtensions = []StaticExtension{
	{Name: "bcmath", Flag: "--enable-bcmath"},
	{Name: "ctype"},
	{Name: "fileinfo"},
	{Name: "filter"},
	{Name: "hash"},
	{Name: "iconv"},
	{Name: "json"},
	{Name: "mbstring", Flag: "--enable-mbstring"},
	{Name: "pdo_sqlite"},
	{Name: "posix"},
	{Name: "session"},
	{Name: "simplexml"},
	{Name: "sockets", Flag: "--enable-sockets"},
	{Name: "sodium", Flag: "--with-sodium"},
	{Name: "tokenizer"},
	{Name: "xml"},
	{Name: "xmlreader"},
	{Name: "xmlwriter"},
	{Name: "curl", Flag: "--with-curl"},
	{Name: "openssl", Flag: "--with-openssl"},
	{Name: "pdo"},
	{Name: "pdo_mysql", Flag: "--with-pdo-mysql=mysqlnd"},
	{Name: "mysqli", Flag: "--with-mysqli=mysqlnd"},
	{Name: "pdo_pgsql", Flag: "--with-pdo-pgsql"},
	{Name: "zlib", Flag: "--with-zlib"},
}

// DynamicExtension 是可选动态扩展（.so + php.ini）。
type DynamicExtension struct {
	Name   string
	Source string // "php-src" 或 "pecl"
}

// DefaultDynamicExtensions 列出所有可勾选的动态扩展，涵盖 php-src 自带与 PECL。
var DefaultDynamicExtensions = []DynamicExtension{
	{Name: "pgsql", Source: "php-src"},
	{Name: "soap", Source: "php-src"},
	{Name: "imap", Source: "php-src"},
	{Name: "ldap", Source: "php-src"},
	{Name: "odbc", Source: "php-src"},
	{Name: "pdo_odbc", Source: "php-src"},
	{Name: "ftp", Source: "php-src"},
	{Name: "shmop", Source: "php-src"},
	{Name: "sysvshm", Source: "php-src"},
	{Name: "sysvmsg", Source: "php-src"},
	{Name: "sysvsem", Source: "php-src"},
	{Name: "gettext", Source: "php-src"},
	{Name: "gmp", Source: "php-src"},
	{Name: "xsl", Source: "php-src"},
	{Name: "sqlite3", Source: "php-src"},
	{Name: "pcntl", Source: "php-src"},
	{Name: "calendar", Source: "php-src"},
	{Name: "readline", Source: "php-src"},
	{Name: "bz2", Source: "php-src"},
	{Name: "intl", Source: "php-src"},
	{Name: "exif", Source: "php-src"},
	{Name: "gd", Source: "php-src"},
	{Name: "dba", Source: "php-src"},
	{Name: "enchant", Source: "php-src"},
	{Name: "pspell", Source: "php-src"},
	{Name: "snmp", Source: "php-src"},
	{Name: "ffi", Source: "php-src"},
	{Name: "pcov", Source: "php-src"},
	{Name: "redis", Source: "pecl"},
	{Name: "mongodb", Source: "pecl"},
	{Name: "imagick", Source: "pecl"},
	{Name: "apcu", Source: "pecl"},
	{Name: "igbinary", Source: "pecl"},
	{Name: "msgpack", Source: "pecl"},
	{Name: "yaml", Source: "pecl"},
	{Name: "protobuf", Source: "pecl"},
	{Name: "ds", Source: "pecl"},
	{Name: "xdebug", Source: "pecl"},
}

// PHPVersions 列出可供选择的 PHP 版本。
var PHPVersions = []string{"8.4", "8.5", "8.6"}

// SwooleOption 描述一个可由用户勾选的 Swoole 编译选项及其前置依赖。
type SwooleOption struct {
	Flag       string
	LabelZH    string
	LabelEN    string
	DefaultOn  bool
	RequireZTS bool
	RequireExt string
	RequirePkg string
	LinuxOnly  bool
}

// SwooleOptions 列出可配置的 Swoole 编译开关；io_uring 仅 Linux 支持且默认关闭。
var SwooleOptions = []SwooleOption{
	{Flag: "--enable-iouring", LabelZH: "io_uring（Linux 5.1+，默认关闭）", LabelEN: "io_uring (Linux 5.1+, off by default)", LinuxOnly: true},
	{Flag: "--enable-swoole-curl", LabelZH: "Swoole CURL Hook", LabelEN: "Swoole CURL Hook", DefaultOn: true},
	{Flag: "--enable-cares", LabelZH: "c-ares 异步 DNS（需 libc-ares 库）", LabelEN: "c-ares async DNS (requires libc-ares)", RequirePkg: "cares"},
	{Flag: "--enable-swoole-pgsql", LabelZH: "Swoole PostgreSQL Hook", LabelEN: "Swoole PostgreSQL Hook"},
	{Flag: "--enable-swoole-thread", LabelZH: "Swoole 线程支持（需 ZTS PHP）", LabelEN: "Swoole thread support (requires ZTS PHP)", RequireZTS: true},
	{Flag: "--enable-brotli", LabelZH: "Brotli 压缩（需系统库）", LabelEN: "Brotli compression (requires system lib)", RequirePkg: "brotli"},
	{Flag: "--enable-zstd", LabelZH: "Zstd 压缩（需系统库）", LabelEN: "Zstd compression (requires system lib)", RequirePkg: "zstd"},
}

// SwooleOptionsForOS 返回指定操作系统可用的 Swoole 编译选项。
// io_uring 仅 Linux 支持，macOS 下需隐藏并过滤。
func SwooleOptionsForOS(goos string) []SwooleOption {
	out := make([]SwooleOption, 0, len(SwooleOptions))
	for _, o := range SwooleOptions {
		if o.LinuxOnly && goos != "linux" {
			continue
		}
		out = append(out, o)
	}
	return out
}

// Config 保存运行时配置；所有组件均从源码编译。
type Config struct {
	InstallDir        string
	Proxy             string
	PkgProxy          bool // 包管理器（apt/brew/dnf/yum）是否使用代理
	StaticExtensions  []string
	DynamicExtensions []string
	PHPVersion        string
	ZTS               bool
	PHPySelected      bool
	SwooleEnabled     bool
	SwooleOptions     []string
	Jobs              int
	DryRun            bool
	NonInteractive    bool
	NoSudo            bool
}

// SavedConfig 是持久化到磁盘的配置；指针字段用于区分「未设置」与「显式设为空/false」。
type SavedConfig struct {
	InstallDir        *string  `json:"install_dir,omitempty"`
	Proxy             *string  `json:"proxy,omitempty"`
	PkgProxy          *bool    `json:"pkg_proxy,omitempty"`
	Jobs              *int     `json:"jobs,omitempty"`
	PHPVersion        *string  `json:"php_version,omitempty"`
	ZTS               *bool    `json:"zts,omitempty"`
	SwooleEnabled     *bool    `json:"swoole_enabled,omitempty"`
	SwooleOptions     []string `json:"swoole_options,omitempty"`
	DynamicExtensions []string `json:"dynamic_extensions,omitempty"`
	Selected          []string `json:"selected,omitempty"`
}

// ConfigPath 返回配置文件路径。
func ConfigPath() (string, error) {
	dir, err := os.UserConfigDir()
	if err != nil {
		return "", err
	}
	return filepath.Join(dir, "tpi", "config.json"), nil
}

// LoadSaved 读取已保存的配置；文件不存在时返回零值。
func LoadSaved() (SavedConfig, error) {
	path, err := ConfigPath()
	if err != nil {
		return SavedConfig{}, err
	}
	data, err := os.ReadFile(path)
	if os.IsNotExist(err) {
		return SavedConfig{}, nil
	}
	if err != nil {
		return SavedConfig{}, err
	}
	var sc SavedConfig
	if err := json.Unmarshal(data, &sc); err != nil {
		return SavedConfig{}, err
	}
	return sc, nil
}

// ApplySaved 将已保存配置覆盖到运行时配置上（配置高于环境变量）。
func (c *Config) ApplySaved(sc SavedConfig) {
	if sc.InstallDir != nil && *sc.InstallDir != "" {
		c.InstallDir = *sc.InstallDir
	}
	if sc.Proxy != nil {
		c.Proxy = *sc.Proxy
	}
	if sc.PkgProxy != nil {
		c.PkgProxy = *sc.PkgProxy
	}
	if sc.Jobs != nil && *sc.Jobs > 0 {
		c.Jobs = *sc.Jobs
	}
	if sc.PHPVersion != nil && *sc.PHPVersion != "" {
		c.PHPVersion = *sc.PHPVersion
	}
	if sc.ZTS != nil {
		c.ZTS = *sc.ZTS
	}
	if sc.SwooleEnabled != nil {
		c.SwooleEnabled = *sc.SwooleEnabled
	}
	if sc.SwooleOptions != nil {
		c.SwooleOptions = append([]string(nil), sc.SwooleOptions...)
	}
	if sc.DynamicExtensions != nil {
		c.DynamicExtensions = append([]string(nil), sc.DynamicExtensions...)
	}
	if c.ZTS {
		c.EnableSwooleThread()
	}
	// 过滤旧配置中已失效的 Swoole 选项，避免 configure 报 unrecognized options。
	valid := make(map[string]bool, len(SwooleOptions))
	for _, o := range SwooleOptionsForOS(runtime.GOOS) {
		valid[o.Flag] = true
	}
	filtered := c.SwooleOptions[:0]
	for _, flag := range c.SwooleOptions {
		if valid[flag] {
			filtered = append(filtered, flag)
		}
	}
	c.SwooleOptions = filtered
}

// Save 将当前配置与界面选项保存到磁盘。
func Save(c Config, selected []string) error {
	path, err := ConfigPath()
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	sc := SavedConfig{
		InstallDir:        strPtr(c.InstallDir),
		Proxy:             strPtr(c.Proxy),
		PkgProxy:          boolPtr(c.PkgProxy),
		Jobs:              intPtr(c.Jobs),
		PHPVersion:        strPtr(c.PHPVersion),
		ZTS:               boolPtr(c.ZTS),
		SwooleEnabled:     boolPtr(c.SwooleEnabled),
		SwooleOptions:     append([]string{}, c.SwooleOptions...),
		DynamicExtensions: append([]string{}, c.DynamicExtensions...),
		Selected:          append([]string{}, selected...),
	}
	data, err := json.MarshalIndent(sc, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(path, data, 0o600)
}

func strPtr(v string) *string { return &v }
func intPtr(v int) *int       { return &v }
func boolPtr(v bool) *bool    { return &v }

// SavedSelected 返回上次保存的组件勾选列表；若配置不存在返回 nil。
func SavedSelected(sc SavedConfig) []string { return sc.Selected }

// StaticFlags 返回默认静态扩展的 configure 开关列表。
func StaticFlags() []string {
	flags := make([]string, 0, len(DefaultStaticExtensions))
	for _, e := range DefaultStaticExtensions {
		if e.Flag != "" {
			flags = append(flags, e.Flag)
		}
	}
	return flags
}

// Load 从环境变量读取配置，并填充默认值。
func Load() Config {
	home, _ := os.UserHomeDir()
	if home == "" {
		home = "."
	}
	installDir := firstEnv("TPI_PREFIX", "TPI_INSTALL_DIR")
	if installDir == "" {
		installDir = filepath.Join(home, ".typephp")
	}
	c := Config{
		InstallDir:        installDir,
		Proxy:             firstEnv("TPI_PROXY", "HTTPS_PROXY", "https_proxy"),
		PkgProxy:          runtime.GOOS == "darwin",
		StaticExtensions:  StaticFlags(),
		DynamicExtensions: []string{},
		PHPVersion:        "8.5",
		ZTS:               false,
		SwooleEnabled:     true,
		SwooleOptions:     defaultSwooleOptions(),
		Jobs:              runtime.NumCPU(),
	}
	if c.Jobs < 1 {
		c.Jobs = 1
	}
	if s := os.Getenv("TPI_JOB"); s != "" {
		if n, err := strconv.Atoi(s); err == nil && n > 0 {
			c.Jobs = n
		}
	}
	if s := os.Getenv("TPI_STATIC_EXTENSIONS"); s != "" {
		c.StaticExtensions = splitFlags(s)
	}
	if s := os.Getenv("TPI_SWOOLE_OPTIONS"); s != "" {
		c.SwooleOptions = splitFlags(s)
	}
	if s := os.Getenv("TPI_PHP_EXTENSIONS"); s != "" {
		c.DynamicExtensions = splitFlags(s)
	}
	if s := os.Getenv("TPI_PECL_EXTENSIONS"); s != "" {
		c.DynamicExtensions = splitFlags(s)
	}
	if s := os.Getenv("TPI_SWOOLE_ENABLED"); strings.EqualFold(s, "0") || strings.EqualFold(s, "false") {
		c.SwooleEnabled = false
	}
	if s := os.Getenv("TPI_PHP_VERSION"); s != "" {
		c.PHPVersion = s
	}
	if s := os.Getenv("TPI_PHP_ZTS"); strings.EqualFold(s, "1") || strings.EqualFold(s, "true") || strings.EqualFold(s, "yes") {
		c.ZTS = true
	}
	if c.ZTS {
		c.EnableSwooleThread()
	}
	return c
}

func defaultSwooleOptions() []string {
	var out []string
	for _, o := range SwooleOptions {
		if o.DefaultOn {
			out = append(out, o.Flag)
		}
	}
	return out
}

func splitFlags(s string) []string {
	var out []string
	for _, part := range strings.FieldsFunc(s, func(r rune) bool { return r == ',' || r == ' ' || r == '\t' }) {
		if part = strings.TrimSpace(part); part != "" {
			out = append(out, part)
		}
	}
	return out
}

func envOr(key, def string) string {
	if v := os.Getenv(key); v != "" {
		return v
	}
	return def
}

func firstEnv(keys ...string) string {
	for _, k := range keys {
		if v := os.Getenv(k); v != "" {
			return v
		}
	}
	return ""
}

// StaticExtensionsForVersion 返回指定 PHP 版本下应静态编译的扩展（含 configure 开关）。
// opcache 在 PHP 8.5 及以上支持静态编译，8.4 仅支持动态加载。
func StaticExtensionsForVersion(version string) []StaticExtension {
	out := append([]StaticExtension(nil), DefaultStaticExtensions...)
	if version != "8.4" {
		// PHP 8.5+ 默认静态启用 opcache，无需 configure 开关。
		out = append(out, StaticExtension{Name: "opcache"})
	}
	return out
}

// StaticExtensionsForConfig 返回当前配置下应静态编译的扩展。
// Swoole 的 pgsql hook 与 pdo_pgsql 静态扩展冲突，启用时移除 pdo_pgsql。
func StaticExtensionsForConfig(cfg Config) []StaticExtension {
	out := StaticExtensionsForVersion(cfg.PHPVersion)
	for _, flag := range cfg.SwooleOptions {
		if flag != "--enable-swoole-pgsql" {
			continue
		}
		filtered := out[:0]
		for _, e := range out {
			if e.Name != "pdo_pgsql" {
				filtered = append(filtered, e)
			}
		}
		break
	}
	return out
}

// StaticExtensionNames 返回指定版本下 TUI 显示的静态扩展名称（含必选的 swoole）。
func StaticExtensionNames(version string) []string {
	return staticExtensionNames(StaticExtensionsForVersion(version))
}

// StaticExtensionNamesForConfig 返回当前配置下 TUI 显示的静态扩展名称（含必选的 swoole）。
func StaticExtensionNamesForConfig(cfg Config) []string {
	return staticExtensionNames(StaticExtensionsForConfig(cfg))
}

func staticExtensionNames(exts []StaticExtension) []string {
	names := make([]string, 0, len(exts)+1)
	for _, e := range exts {
		names = append(names, e.Name)
	}
	return append(names, "swoole")
}

// ConfigureArgs 生成 PHP 的 configure 完整命令参数，供安装执行与确认页预览共用。
func ConfigureArgs(cfg Config, goos string) []string {
	prefix := filepath.Join(cfg.InstallDir, "php-"+cfg.PHPVersion)
	args := []string{
		"./configure",
		"--prefix=" + prefix,
		"--enable-embed",
		"--with-pic",
		"--with-config-file-scan-dir=" + prefix + "/etc/php/conf.d",
	}
	if cfg.ZTS {
		args = append(args, "--enable-zts")
	}
	for _, e := range StaticExtensionsForConfig(cfg) {
		if e.Flag != "" {
			args = append(args, e.Flag)
		}
	}
	if cfg.SwooleEnabled {
		valid := make(map[string]bool)
		for _, o := range SwooleOptionsForOS(goos) {
			valid[o.Flag] = true
		}
		args = append(args, "--enable-swoole")
		for _, flag := range cfg.SwooleOptions {
			if valid[flag] {
				args = append(args, flag)
			}
		}
	}
	if goos == "darwin" {
		args = append(args, "--enable-darwin-standalone")
	}
	return args
}

// DynamicExtensionsForVersion 返回指定版本下可选动态扩展列表。
func DynamicExtensionsForVersion(version string) []DynamicExtension {
	out := append([]DynamicExtension(nil), DefaultDynamicExtensions...)
	if version == "8.4" {
		out = append([]DynamicExtension{{Name: "opcache", Source: "php-src"}}, out...)
	}
	return out
}

// EnableSwooleThread 确保 ZTS 下默认开启 Swoole 线程支持。
func (c *Config) EnableSwooleThread() {
	const flag = "--enable-swoole-thread"
	for _, f := range c.SwooleOptions {
		if f == flag {
			return
		}
	}
	c.SwooleOptions = append(c.SwooleOptions, flag)
}
