package system

import (
	"os/exec"
	"strings"
)

// CompilerPackages 返回编译期工具链包（gcc / clang / cmake / make / autoconf / bison / re2c 等）。
// 这些工具只属于「编译期工具链」组件，不出现在「系统依赖库」中。
func CompilerPackages(pm string) []string {
	switch pm {
	case "apt-get":
		return []string{"build-essential", "gcc", "g++", "clang", "lld", "cmake", "make", "pkg-config", "autoconf", "bison", "re2c"}
	case "dnf":
		return []string{"gcc", "gcc-c++", "clang", "lld", "cmake", "make", "pkgconf-pkg-config", "autoconf", "bison", "re2c"}
	case "yum":
		return []string{"gcc", "gcc-c++", "clang", "lld", "cmake", "make", "pkgconfig", "autoconf", "bison", "re2c"}
	case "brew":
		return []string{"cmake", "pkg-config", "autoconf", "automake", "libtool", "bison", "re2c", "llvm"}
	default:
		return nil
	}
}

// DependencyGroups 仅包含系统库开发包（lib* / *-devel），不含编译工具与系统 PHP 开发包。
// tpi 自行编译 PHP，动态扩展使用自编译 PHP 自带的 phpize/pecl，无需 php-pear/php-dev。
var DependencyGroups = []Group{
	{
		ID: "base-libs", Name: "基础系统库",
		Packages: map[string][]string{
			"apt-get": {"libxml2-dev", "libsqlite3-dev", "libpq-dev"},
			"dnf":     {"libxml2-devel", "sqlite-devel", "postgresql-devel"},
			"yum":     {"libxml2-devel", "sqlite-devel", "postgresql-devel"},
			"brew":    {"libxml2", "sqlite", "libpq"},
		},
	},
	{
		ID: "gmp", Name: "高精度数学库 (GMP/MPFR)",
		Packages: map[string][]string{
			"apt-get": {"libgmp-dev", "libmpfr-dev"},
			"dnf":     {"gmp-devel", "mpfr-devel"},
			"yum":     {"gmp-devel", "mpfr-devel"},
			"brew":    {"gmp", "mpfr"},
		},
	},
	{
		ID: "cares", Name: "c-ares 异步 DNS 库（Swoole 依赖）",
		Packages: map[string][]string{
			"apt-get": {"libc-ares-dev"},
			"dnf":     {"c-ares-devel"},
			"yum":     {"c-ares-devel"},
			"brew":    {"c-ares"},
		},
	},
	{
		ID: "brotli", Name: "Brotli 压缩库（Swoole 依赖）",
		Packages: map[string][]string{
			"apt-get": {"libbrotli-dev"},
			"dnf":     {"brotli-devel"},
			"yum":     {"brotli-devel"},
			"brew":    {"brotli"},
		},
	},
	{
		ID: "zstd", Name: "Zstd 压缩库（Swoole 依赖）",
		Packages: map[string][]string{
			"apt-get": {"libzstd-dev"},
			"dnf":     {"libzstd-devel"},
			"yum":     {"libzstd-devel"},
			"brew":    {"zstd"},
		},
	},
	{
		ID: "python-embed", Name: "Python Embed 库（phpy 依赖）",
		Packages: map[string][]string{
			"apt-get": {"python3-dev"},
			"dnf":     {"python3-devel", "python3-libs"},
			"yum":     {"python3-devel", "python3-libs"},
			"brew":    {"python@3.12"},
		},
	},
	{
		ID: "php-ext-libs", Name: "PHP 扩展依赖库",
		Packages: map[string][]string{
			"apt-get": {"libssl-dev", "libcurl4-openssl-dev", "zlib1g-dev", "libbz2-dev", "libonig-dev", "libzip-dev", "libicu-dev", "libxslt1-dev", "libsodium-dev"},
			"dnf":     {"openssl-devel", "libcurl-devel", "zlib-devel", "bzip2-devel", "oniguruma-devel", "libzip-devel", "libicu-devel", "libxslt-devel", "libsodium-devel"},
			"yum":     {"openssl-devel", "libcurl-devel", "zlib-devel", "bzip2-devel", "oniguruma-devel", "libzip-devel", "libicu-devel", "libxslt-devel", "libsodium-devel"},
			"brew":    {"openssl@3", "curl", "zlib", "bzip2", "oniguruma", "libzip", "icu4c", "libxslt", "libsodium"},
		},
	},
}

// PythonToolPackages 返回 phpy 所需的 Python 解释器工具包。
func PythonToolPackages(pm string) []string {
	switch pm {
	case "apt-get", "dnf", "yum":
		return []string{"python3"}
	case "brew":
		return []string{"python@3.12"}
	default:
		return nil
	}
}

// Group 是一组逻辑相关的系统包。
type Group struct {
	ID       string
	Name     string
	Packages map[string][]string
}

// PackagesFor 返回当前包管理器下该组的包列表。
func (g Group) PackagesFor(pm string) []string {
	return g.Packages[pm]
}

// InstallCommand 构造系统包安装命令（不含 sudo 前缀）。
func InstallCommand(pm string, pkgs []string) []string {
	if len(pkgs) == 0 {
		return nil
	}
	switch pm {
	case "apt-get":
		return append([]string{"apt-get", "install", "-y"}, pkgs...)
	case "dnf", "yum":
		return append([]string{pm, "install", "-y"}, pkgs...)
	case "brew":
		return append([]string{"brew", "install"}, pkgs...)
	default:
		return nil
	}
}

// RefreshCommand 构造包索引刷新命令（不含 sudo 前缀）。
func RefreshCommand(pm string) []string {
	switch pm {
	case "apt-get":
		return []string{"apt-get", "update"}
	case "dnf", "yum":
		return []string{pm, "makecache"}
	default:
		return nil
	}
}

// IsPackageInstalled 检查某个系统包是否已安装。
func IsPackageInstalled(pm, pkg string) bool {
	var out []byte
	var err error
	switch pm {
	case "apt-get":
		out, err = exec.Command("dpkg-query", "-W", "-f=${Status}", pkg).Output()
	case "dnf", "yum":
		out, err = exec.Command("rpm", "-q", pkg).Output()
	default:
		return false
	}
	if err != nil {
		return false
	}
	return strings.Contains(string(out), "install ok installed") || strings.TrimSpace(string(out)) != ""
}

// InstalledPackages 一次性查询当前包管理器下全部已安装包，避免逐包 fork 子进程。
func InstalledPackages(pm string) map[string]bool {
	set := make(map[string]bool)
	var args []string
	switch pm {
	case "apt-get":
		args = []string{"dpkg-query", "-W", "-f=${Package}\n"}
	case "dnf", "yum":
		args = []string{"rpm", "-qa"}
	case "brew":
		args = []string{"brew", "list", "--formula"}
	default:
		return set
	}
	out, err := exec.Command(args[0], args[1:]...).Output()
	if err != nil {
		return set
	}
	for _, line := range strings.Split(string(out), "\n") {
		if name := strings.TrimSpace(line); name != "" {
			set[name] = true
		}
	}
	return set
}
