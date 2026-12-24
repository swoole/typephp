package steps

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"strings"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/fetch"
	"github.com/swoole/typephp/installer/internal/i18n"
	"github.com/swoole/typephp/installer/internal/system"
)

// Install 从源码安装一个组件。
func Install(ctx context.Context, r *Runner, id ID) error {
	step := findStep(id)
	if step.ID == "" {
		return errors.New(i18n.T("err.unknown_step", id))
	}
	r.emit(Event{StepID: id, Status: Running, Line: i18n.T("status.begin", step.Title)})
	var err error
	switch id {
	case SystemDeps:
		err = installSystemDeps(ctx, r)
	case Compiler:
		err = installCompiler(ctx, r)
	case LibPHP:
		err = installLibPHP(ctx, r)
	case LibPHPX:
		err = installLibPHPX(ctx, r)
	case PHPExt:
		err = installPHPExt(ctx, r)
	case PHPy:
		err = installPHPy(ctx, r)
	case TPC:
		err = installTPC(ctx, r)
	}
	if err != nil {
		r.emit(Event{StepID: id, Status: Failed, Err: err})
		return err
	}
	r.emit(Event{StepID: id, Status: Done, Line: i18n.T("status.finish", step.Title)})
	return nil
}

func findStep(id ID) Step {
	for _, s := range Catalog() {
		if s.ID == id {
			return s
		}
	}
	return Step{}
}

func installPkgCommand(ctx context.Context, r *Runner, id ID, pm string, pkgs []string) error {
	var extra []string
	if pm == "brew" {
		// 避免 brew 自动更新/分析卡住。
		extra = []string{
			"HOMEBREW_NO_AUTO_UPDATE=1",
			"HOMEBREW_NO_ANALYTICS=1",
			"HOMEBREW_NO_INSTALL_CLEANUP=1",
		}
	}
	return r.PackageCommand(ctx, id, system.InstallCommand(pm, pkgs), "", extra)
}

func installSystemDeps(ctx context.Context, r *Runner) error {
	pm := r.Info.PkgManager
	if pm == "" {
		return errors.New(i18n.T("err.no_pkg_manager"))
	}
	missing := PendingPackages(PackagePlan(r.Cfg, r.Info, string(SystemDeps)))
	if len(missing) == 0 {
		r.log(SystemDeps, i18n.T("status.deps_ready"))
		return nil
	}
	if cmd := system.RefreshCommand(pm); len(cmd) > 0 && !r.Cfg.DryRun {
		if err := r.RootCommand(ctx, SystemDeps, cmd, ""); err != nil {
			r.log(SystemDeps, i18n.T("status.refresh_fail", err))
		}
	}
	return installPkgCommand(ctx, r, SystemDeps, pm, missing)
}

func installCompiler(ctx context.Context, r *Runner) error {
	if r.Info.PkgManager == "" {
		return errors.New(i18n.T("err.no_pkg_manager"))
	}
	missing := PendingPackages(PackagePlan(r.Cfg, r.Info, string(Compiler)))
	if len(missing) == 0 {
		r.log(Compiler, i18n.T("status.tool_ready"))
		return nil
	}
	return installPkgCommand(ctx, r, Compiler, r.Info.PkgManager, missing)
}

func fileExists(path string) bool {
	info, err := os.Stat(path)
	return err == nil && info.Mode().IsRegular()
}

// phpBuilt 判断目标前缀下是否已有编译好的 PHP 与 libphp.so。
func phpBuilt(r *Runner) bool {
	prefix := r.phpPrefix()
	return fileExists(filepath.Join(prefix, "bin", "php")) &&
		(fileExists(filepath.Join(prefix, "lib", "libphp.so")) || fileExists(filepath.Join(prefix, "lib", "libphp.dylib")))
}

// phpxBuilt 判断 libphpx 库是否已编译。
func phpxBuilt(r *Runner) bool {
	src := filepath.Join(r.Cfg.InstallDir, "src", "phpx")
	prefix := r.phpPrefix()
	return fileExists(filepath.Join(src, "lib", "libphpx.so")) ||
		fileExists(filepath.Join(src, "lib", "libphpx.dylib")) ||
		fileExists(filepath.Join(prefix, "lib", "libphpx.so")) ||
		fileExists(filepath.Join(prefix, "lib", "libphpx.dylib"))
}

// extensionDir 通过自编译 php-config 获取扩展目录。
func extensionDir(r *Runner) string {
	phpConfig := filepath.Join(r.phpBinDir(), "php-config")
	if !fileExists(phpConfig) {
		return ""
	}
	dir, err := runCapture(phpConfig, "--extension-dir")
	if err != nil {
		return ""
	}
	return strings.TrimSpace(dir)
}

func extensionBuilt(r *Runner, name string) bool {
	dir := extensionDir(r)
	return dir != "" && fileExists(filepath.Join(dir, name+".so"))
}

// darwinConfigureEnv 为 macOS Homebrew 的 keg-only 及非默认链接库注入 configure 搜索路径。
func darwinConfigureEnv(r *Runner) []string {
	prefix := "/opt/homebrew"
	if out, err := runCapture("brew", "--prefix"); err == nil && out != "" {
		prefix = strings.TrimSpace(out)
	}
	names := []string{
		"libpq", "icu4c", "libxslt", "openssl@3", "zlib", "bzip2", "oniguruma",
		"libzip", "libsodium", "curl", "gmp", "mpfr", "c-ares", "brotli", "zstd",
	}
	pkgPaths := []string{prefix + "/lib/pkgconfig"}
	includes := []string{"-I" + prefix + "/include"}
	libs := []string{"-L" + prefix + "/lib"}
	var bins []string
	for _, name := range names {
		matches, _ := filepath.Glob(prefix + "/opt/" + name)
		versioned, _ := filepath.Glob(prefix + "/opt/" + name + "@*")
		for _, dir := range append(matches, versioned...) {
			info, err := os.Stat(dir)
			if err != nil || !info.IsDir() {
				continue
			}
			pkgPaths = append(pkgPaths, dir+"/lib/pkgconfig")
			includes = append(includes, "-I"+dir+"/include")
			libs = append(libs, "-L"+dir+"/lib")
			bins = append(bins, dir+"/bin")
		}
	}
	if old := os.Getenv("PKG_CONFIG_PATH"); old != "" {
		pkgPaths = append(pkgPaths, old)
	}
	if old := os.Getenv("CPPFLAGS"); old != "" {
		includes = append(includes, old)
	}
	if old := os.Getenv("LDFLAGS"); old != "" {
		libs = append(libs, old)
	}
	return []string{
		"PKG_CONFIG_PATH=" + strings.Join(pkgPaths, ":"),
		"CPPFLAGS=" + strings.Join(includes, " "),
		"LDFLAGS=" + strings.Join(libs, " "),
		"PATH=" + strings.Join(append(bins, os.Getenv("PATH")), ":"),
	}
}

func installLibPHP(ctx context.Context, r *Runner) error {
	if phpBuilt(r) {
		r.log(LibPHP, i18n.T("status.php_exists", r.phpPrefix()))
		return nil
	}
	src, err := fetch.Ensure(r.Cfg.InstallDir, "php-src", r.Cfg.PHPVersion, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(LibPHP))
	if err != nil {
		return err
	}
	// 重新编译前清理上一轮构建产物，避免残留的 config.cache / 目标文件干扰。
	_ = os.Remove(filepath.Join(src, "config.cache"))
	if _, err := os.Stat(filepath.Join(src, "Makefile")); err == nil {
		if err := r.Command(ctx, LibPHP, []string{"make", "distclean"}, src); err != nil {
			r.log(LibPHP, fmt.Sprintf("make distclean 返回非零，继续重新 configure: %v", err))
		}
	}
	args := config.ConfigureArgs(r.Cfg, r.Info.OS)
	// Swoole 默认静态编译；需先链接源码并重新生成 configure，才能识别 Swoole 选项。
	if r.Cfg.SwooleEnabled {
		if err := validateSwooleOptions(r); err != nil {
			return err
		}
		if err := prepareSwooleSource(r, src); err != nil {
			return err
		}
		if err := r.Command(ctx, LibPHP, []string{"./buildconf", "--force"}, src); err != nil {
			return err
		}
	}
	var configureEnv []string
	if r.Info.OS == "darwin" {
		configureEnv = darwinConfigureEnv(r)
	}
	if err := r.CommandWithEnv(ctx, LibPHP, args, src, configureEnv); err != nil {
		return err
	}
	if err := r.Command(ctx, LibPHP, []string{"make", r.JobsFlag()}, src); err != nil {
		return err
	}
	return r.RootCommand(ctx, LibPHP, []string{"make", "install"}, src)
}

func installLibPHPX(ctx context.Context, r *Runner) error {
	if phpxBuilt(r) {
		r.log(LibPHPX, i18n.T("status.phpx_exists"))
		return nil
	}
	src, err := fetch.Ensure(r.Cfg.InstallDir, "phpx", r.Cfg.PHPVersion, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(LibPHPX))
	if err != nil {
		return err
	}
	phpDir := r.phpPrefix()
	build := filepath.Join(src, "build")
	cfg := []string{"cmake", "-S", src, "-B", build, "-DCMAKE_BUILD_TYPE=Release", "-Dphp_dir=" + phpDir}
	if err := r.Command(ctx, LibPHPX, cfg, ""); err != nil {
		return err
	}
	return r.Command(ctx, LibPHPX, []string{"cmake", "--build", build, "--parallel", r.JobsArg(), "--target", "phpx"}, "")
}

// prepareSwooleSource 将 Swoole 源码链接到 php-src/ext/swoole，供 --enable-swoole 静态编译。
func prepareSwooleSource(r *Runner, phpSrc string) error {
	swooleSrc, err := fetch.Ensure(r.Cfg.InstallDir, "swoole-src", r.Cfg.PHPVersion, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(LibPHP))
	if err != nil {
		return err
	}
	target := filepath.Join(phpSrc, "ext", "swoole")
	if _, err := os.Lstat(target); err == nil {
		return nil
	}
	r.log(LibPHP, i18n.T("status.link_swoole", target, swooleSrc))
	if r.Cfg.DryRun {
		return nil
	}
	if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
		return err
	}
	return os.Symlink(swooleSrc, target)
}

// installPHPExt 安装选中的动态扩展 安装动态扩展，并把 extension=<name>.so 写入 php.ini 扫描目录。
func installPHPExt(ctx context.Context, r *Runner) error {
	if len(r.Cfg.DynamicExtensions) == 0 {
		r.log(PHPExt, i18n.T("status.pecl_empty"))
		return nil
	}
	iniLines := []string{"; enabled by tpi (dynamic extensions)"}
	for _, name := range r.Cfg.DynamicExtensions {
		if name == "" {
			continue
		}
		if err := installDynamicExtension(ctx, r, name); err != nil {
			return err
		}
		iniLines = append(iniLines, "extension="+name+".so")
	}
	if r.Cfg.DryRun {
		r.log(PHPExt, i18n.T("status.ini_dry", strings.Join(iniLines, "; ")))
		return nil
	}
	return appendINI(ctx, r, PHPExt, iniLines)
}

// installDynamicExtension 下载并手动编译动态扩展，全程使用自编译 PHP 的 phpize/php-config。
func installDynamicExtension(ctx context.Context, r *Runner, name string) error {
	if extensionBuilt(r, name) {
		r.log(PHPExt, i18n.T("status.ext_exists", name+".so"))
		return nil
	}
	phpize, phpConfig, err := r.phpBuildTools()
	if err != nil {
		return err
	}
	var src string
	if dynamicExtensionSource(r.Cfg.DynamicExtensions, name) == "php-src" {
		phpSrc, err := fetch.Ensure(r.Cfg.InstallDir, "php-src", r.Cfg.PHPVersion, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(PHPExt))
		if err != nil {
			return err
		}
		src = filepath.Join(phpSrc, "ext", name)
		if !r.Cfg.DryRun {
			if _, err := os.Stat(filepath.Join(src, "config.m4")); err != nil {
				return errors.New(i18n.T("err.ext_src"))
			}
		}
	} else {
		src, err = fetch.EnsurePECL(r.Cfg.InstallDir, name, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(PHPExt))
		if err != nil {
			return err
		}
	}
	if err := r.Command(ctx, PHPExt, []string{phpize}, src); err != nil {
		return err
	}
	if err := r.Command(ctx, PHPExt, []string{"./configure", "--with-php-config=" + phpConfig}, src); err != nil {
		return err
	}
	if err := r.Command(ctx, PHPExt, []string{"make", r.JobsFlag()}, src); err != nil {
		return err
	}
	return r.RootCommand(ctx, PHPExt, []string{"make", "install"}, src)
}

// phpBuildTools 返回自编译 PHP 的 phpize 与 php-config 绝对路径。
func (r *Runner) phpBuildTools() (string, string, error) {
	bin := r.phpBinDir()
	phpize := filepath.Join(bin, "phpize")
	phpConfig := filepath.Join(bin, "php-config")
	if !r.Cfg.DryRun {
		if _, err := os.Stat(phpize); err != nil {
			return "", "", errors.New(i18n.T("err.phpize", phpize))
		}
		if _, err := os.Stat(phpConfig); err != nil {
			return "", "", errors.New(i18n.T("err.php_config", phpConfig))
		}
	}
	return phpize, phpConfig, nil
}

// phpPrefix 返回 tpi 自编译 PHP 的安装前缀。
func (r *Runner) phpPrefix() string {
	return filepath.Join(r.Cfg.InstallDir, "php-"+r.Cfg.PHPVersion)
}

// phpBinDir 返回 tpi 自编译 PHP 的 bin 目录。
func (r *Runner) phpBinDir() string {
	return filepath.Join(r.phpPrefix(), "bin")
}

func dynamicExtensionSource(selected []string, name string) string {
	for _, d := range config.DefaultDynamicExtensions {
		if d.Name == name {
			return d.Source
		}
	}
	return "pecl"
}

// installPythonEmbed 安装 phpy 所需的 Python Embed 开发包。
func installPythonEmbed(ctx context.Context, r *Runner) error {
	return ensurePackageGroup(ctx, r, "python-embed")
}

// installPHPy 安装 phpy 扩展（依赖 Python Embed）。
func installPHPy(ctx context.Context, r *Runner) error {
	if extensionBuilt(r, "phpy") {
		r.log(PHPy, i18n.T("status.ext_exists", "phpy.so"))
		if r.Cfg.DryRun {
			return nil
		}
		return appendINI(ctx, r, PHPy, []string{"; enabled by tpi (phpy)", "extension=phpy.so"})
	}
	if err := installPythonEmbed(ctx, r); err != nil {
		return err
	}
	src, err := fetch.Ensure(r.Cfg.InstallDir, "phpy", r.Cfg.PHPVersion, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(PHPy))
	if err != nil {
		return err
	}
	phpDir := r.phpPrefix()
	build := filepath.Join(src, "build")
	cfg := []string{"cmake", "-S", src, "-B", build, "-DCMAKE_BUILD_TYPE=Release", "-Dphp_dir=" + phpDir}
	if err := r.Command(ctx, PHPy, cfg, ""); err != nil {
		return err
	}
	if err := r.Command(ctx, PHPy, []string{"cmake", "--build", build, "--parallel", r.JobsArg()}, ""); err != nil {
		return err
	}
	if r.Cfg.DryRun {
		return nil
	}
	return appendINI(ctx, r, PHPy, []string{"; enabled by tpi (phpy)", "extension=phpy.so"})
}

func phpIniDir(r *Runner) (string, error) {
	phpConfig := r.phpBinDir() + "/php-config"
	if _, err := os.Stat(phpConfig); err != nil {
		return "", errors.New(i18n.T("err.php_config", phpConfig))
	}
	out, err := runCapture(phpConfig, "--configure-options")
	if err != nil {
		return "", err
	}
	for _, part := range strings.Fields(out) {
		if strings.HasPrefix(part, "--with-config-file-scan-dir=") {
			return strings.TrimPrefix(part, "--with-config-file-scan-dir="), nil
		}
	}
	// 自编译 PHP 未显式指定该选项时，回退到安装前缀下的标准 ini 扫描目录。
	return filepath.Join(r.phpPrefix(), "etc", "php", "conf.d"), nil
}

// appendINI 写入 tpi 管理的扩展 ini，合并既有内容并去重，避免重复加载扩展。
func appendINI(ctx context.Context, r *Runner, id ID, lines []string) error {
	dir, err := phpIniDir(r)
	if err != nil {
		return err
	}
	ini := filepath.Join(dir, "tpi-extensions.ini")
	existing, _ := os.ReadFile(ini)
	seen := make(map[string]bool)
	var all []string
	for _, line := range append(strings.Split(strings.TrimRight(string(existing), "\n"), "\n"), lines...) {
		if strings.TrimSpace(line) == "" || seen[line] {
			continue
		}
		seen[line] = true
		all = append(all, line)
	}
	content := strings.Join(all, "\n") + "\n"
	if err := os.MkdirAll(dir, 0o755); err == nil {
		if err := os.WriteFile(ini, []byte(content), 0o644); err == nil {
			return nil
		}
	}
	return r.RootWriteFile(ctx, id, ini, content)
}

func installTPC(ctx context.Context, r *Runner) error {
	src, err := fetch.Ensure(r.Cfg.InstallDir, "typephp", r.Cfg.PHPVersion, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(TPC))
	if err != nil {
		return err
	}
	php := r.phpBinDir() + "/php"
	if !r.Cfg.DryRun {
		if _, err := os.Stat(php); err != nil {
			return errors.New(i18n.T("err.php_bin", php))
		}
	}
	composer, err := fetch.EnsureComposer(r.Cfg.InstallDir, r.Cfg.Proxy, r.Cfg.DryRun, r.emitter(TPC))
	if err != nil {
		return err
	}
	phpxHome := filepath.Join(r.Cfg.InstallDir, "src", "phpx")
	phpxLib := "libphpx.so"
	if runtime.GOOS == "darwin" {
		phpxLib = "libphpx.dylib"
	}
	if !r.Cfg.DryRun {
		if _, err := os.Stat(filepath.Join(phpxHome, "lib", phpxLib)); err != nil {
			return errors.New(i18n.T("err.phpx_lib", phpxHome))
		}
	}
	env := []string{"PHPX_HOME=" + phpxHome}
	composerArgs := []string{
		php, composer, "install", "--no-dev", "--prefer-dist", "--no-progress",
		"--classmap-authoritative", "--working-dir=" + src,
	}
	if err := r.CommandWithEnv(ctx, TPC, composerArgs, src, env); err != nil {
		return err
	}
	if !r.Cfg.DryRun {
		if _, err := os.Stat(filepath.Join(src, "vendor", "autoload.php")); err != nil {
			return errors.New(i18n.T("err.vendor_autoload"))
		}
	}
	args := []string{php, "bin/tpc.php", "project.yml", "--job", r.JobsArg(), "--no-progress"}
	if err := r.CommandWithEnv(ctx, TPC, args, src, env); err != nil {
		return err
	}
	if r.Cfg.DryRun {
		return nil
	}
	bin := filepath.Join(src, "tpc")
	info, err := os.Stat(bin)
	if err != nil {
		return errors.New(i18n.T("err.tpc_missing", err))
	}
	destDir := filepath.Join(r.Cfg.InstallDir, "bin")
	if err := os.MkdirAll(destDir, 0o755); err != nil {
		return err
	}
	dest := filepath.Join(destDir, "tpc")
	in, err := os.Open(bin)
	if err != nil {
		return err
	}
	defer in.Close()
	out, err := os.OpenFile(dest, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, info.Mode()|0o755)
	if err != nil {
		return err
	}
	defer out.Close()
	if _, err := io.Copy(out, in); err != nil {
		return err
	}
	r.log(TPC, i18n.T("status.tpc_path", dest))
	return nil
}

// validateSwooleOptions 校验用户选择的 Swoole 编译选项的前置依赖。
func validateSwooleOptions(r *Runner) error {
	for _, flag := range r.Cfg.SwooleOptions {
		for _, opt := range config.SwooleOptions {
			if opt.Flag != flag {
				continue
			}
			if opt.RequireZTS && !r.Cfg.ZTS {
				return errors.New(i18n.T("err.need_zts", flag))
			}
			if opt.RequireExt != "" && !staticExtensionEnabled(r.Cfg.StaticExtensions, opt.RequireExt) {
				return errors.New(i18n.T("err.need_ext", flag, opt.RequireExt))
			}
			if opt.RequirePkg != "" {
				if err := ensurePackageGroup(context.Background(), r, opt.RequirePkg); err != nil {
					return err
				}
			}
		}
	}
	return nil
}

func staticExtensionEnabled(flags []string, name string) bool {
	for _, f := range flags {
		if f == "--enable-"+name || f == "--with-"+name {
			return true
		}
	}
	return false
}

// ensurePackageGroup 按需安装指定系统依赖组（若存在缺失包）。
func ensurePackageGroup(ctx context.Context, r *Runner, groupID string) error {
	pm := r.Info.PkgManager
	if pm == "" {
		return errors.New(i18n.T("err.no_pkg_manager"))
	}
	var pkgs []string
	for _, g := range system.DependencyGroups {
		if g.ID == groupID {
			pkgs = g.PackagesFor(pm)
			break
		}
	}
	if len(pkgs) == 0 {
		return nil
	}
	var missing []string
	if r.Cfg.DryRun {
		missing = pkgs
	} else {
		installed := system.InstalledPackages(pm)
		for _, p := range pkgs {
			if !installed[p] {
				missing = append(missing, p)
			}
		}
	}
	if len(missing) == 0 {
		return nil
	}
	return installPkgCommand(ctx, r, LibPHP, pm, missing)
}
