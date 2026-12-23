package system

import (
	"os"
	"os/exec"
	"path/filepath"
	"strings"
)

// PythonInfo 描述当前主机的 Python 与 python-dev 安装情况。
type PythonInfo struct {
	Found      bool
	Executable string
	Version    string
	IncludeDir string
	Headers    bool // Python.h 是否存在
	LibDir     string
	LibName    string
	LibPath    string // libpython3.x.so 的实际路径
	LibFound   bool
}

// DetectPython 后台一次性探测 Python 解释器、开发头文件与 libpython3.x.so。
func DetectPython() PythonInfo {
	var info PythonInfo
	for _, name := range []string{"python3", "python3.12", "python3.11", "python3.10", "python"} {
		if p, err := exec.LookPath(name); err == nil {
			info.Executable = p
			info.Found = true
			break
		}
	}
	if !info.Found {
		return info
	}
	if out, err := exec.Command(info.Executable, "--version").CombinedOutput(); err == nil {
		info.Version = strings.TrimSpace(strings.TrimPrefix(string(out), "Python "))
	}
	// 通过 sysconfig 获取 include / lib 目录及 libpython 文件名。
	script := "import sysconfig; print(sysconfig.get_path('include')); print(sysconfig.get_config_var('LIBDIR') or ''); print(sysconfig.get_config_var('LDLIBRARY') or '')"
	if out, err := exec.Command(info.Executable, "-c", script).Output(); err == nil {
		lines := strings.Split(strings.TrimSpace(string(out)), "\n")
		if len(lines) >= 1 {
			info.IncludeDir = strings.TrimSpace(lines[0])
		}
		if len(lines) >= 2 {
			info.LibDir = strings.TrimSpace(lines[1])
		}
		if len(lines) >= 3 {
			info.LibName = strings.TrimSpace(lines[2])
		}
	}
	if info.IncludeDir != "" {
		if _, err := os.Stat(filepath.Join(info.IncludeDir, "Python.h")); err == nil {
			info.Headers = true
		}
	}
	if info.LibName != "" {
		dirs := []string{}
		if info.LibDir != "" {
			dirs = append(dirs, info.LibDir)
		}
		dirs = append(dirs, "/usr/lib/x86_64-linux-gnu", "/usr/lib64", "/usr/local/lib", "/usr/lib")
		for _, dir := range dirs {
			if dir == "" {
				continue
			}
			candidate := filepath.Join(dir, info.LibName)
			if _, err := os.Stat(candidate); err == nil {
				info.LibPath = candidate
				info.LibFound = true
				break
			}
		}
	}
	return info
}
