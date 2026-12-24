package system

import (
	"os"
	"os/exec"
	"runtime"
	"strings"
)

// Info 描述当前主机环境。
type Info struct {
	OS          string // linux / darwin
	Arch        string // x64 / arm64
	PkgManager  string // apt-get / dnf / yum / brew
	UseSudo     bool
	 tools       map[string]string
}

// Detect 探测操作系统、架构、包管理器与已安装工具。
func Detect() Info {
	info := Info{
		OS:     runtime.GOOS,
		Arch:   map[string]string{"amd64": "x64", "arm64": "arm64"}[runtime.GOARCH],
		tools:  make(map[string]string),
	}
	if info.Arch == "" {
		info.Arch = runtime.GOARCH
	}
	switch info.OS {
	case "linux":
		for _, pm := range []string{"apt-get", "dnf", "yum"} {
			if _, err := exec.LookPath(pm); err == nil {
				info.PkgManager = pm
				break
			}
		}
	case "darwin":
		if _, err := exec.LookPath("brew"); err == nil {
			info.PkgManager = "brew"
		}
	}
	info.UseSudo = os.Geteuid() != 0 && info.PkgManager != "brew"
	for _, tool := range []string{
		"gcc", "g++", "clang", "clang++", "cmake", "make", "ninja",
		"php", "php-config", "phpize", "pkg-config", "autoconf",
		"bison", "re2c", "curl", "tar", "sudo",
	} {
		if p, err := exec.LookPath(tool); err == nil {
			info.tools[tool] = p
		}
	}
	return info
}

// HasTool 返回指定工具是否已在 PATH 中。
func (i Info) HasTool(name string) bool {
	_, ok := i.tools[name]
	return ok
}

// ToolPath 返回工具的绝对路径。
func (i Info) ToolPath(name string) string {
	return i.tools[name]
}

// PHPPrefix 通过 php-config --prefix 获取 PHP 安装前缀。
func PHPPrefix() (string, error) {
	out, err := exec.Command("php-config", "--prefix").Output()
	return strings.TrimSpace(string(out)), err
}

// PHPExtensionDir 通过 php-config --extension-dir 获取扩展目录。
func PHPExtensionDir() (string, error) {
	out, err := exec.Command("php-config", "--extension-dir").Output()
	return strings.TrimSpace(string(out)), err
}

// PHPVersion 返回 PHP 主次版本，例如 8.5。
func PHPVersion() (string, error) {
	out, err := exec.Command("php-config", "--vernum").Output()
	if err != nil {
		return "", err
	}
	v := strings.TrimSpace(string(out))
	if len(v) >= 3 {
		return v[:1] + "." + v[1:3], nil
	}
	return v, nil
}
