package steps

import (
	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/system"
)

// PackageStatus 描述一个系统包的安装状态。
type PackageStatus struct {
	Name      string
	Group     string
	Installed bool
	Reason    string
}

// extensionPackages 返回指定动态扩展在当前包管理器下的额外系统依赖。
func extensionPackages(pm, name string) []string {
	groups := map[string]map[string][]string{
		"pdo_pgsql": {"apt-get": {"libpq-dev"}, "dnf": {"postgresql-devel"}, "yum": {"postgresql-devel"}, "brew": {"libpq"}},
		"pgsql":     {"apt-get": {"libpq-dev"}, "dnf": {"postgresql-devel"}, "yum": {"postgresql-devel"}, "brew": {"libpq"}},
		"ldap":      {"apt-get": {"libldap2-dev"}, "dnf": {"openldap-devel"}, "yum": {"openldap-devel"}, "brew": {"openldap"}},
		"imap":      {"apt-get": {"libc-client-dev"}, "dnf": {"uw-imap-devel"}, "yum": {"uw-imap-devel"}, "brew": {"imap-uw"}},
		"odbc":      {"apt-get": {"unixodbc-dev"}, "dnf": {"unixODBC-devel"}, "yum": {"unixODBC-devel"}, "brew": {"unixodbc"}},
		"pdo_odbc":  {"apt-get": {"unixodbc-dev"}, "dnf": {"unixODBC-devel"}, "yum": {"unixODBC-devel"}, "brew": {"unixodbc"}},
		"snmp":      {"apt-get": {"libsnmp-dev"}, "dnf": {"net-snmp-devel"}, "yum": {"net-snmp-devel"}, "brew": {"net-snmp"}},
		"enchant":   {"apt-get": {"libenchant-2-dev"}, "dnf": {"enchant2-devel"}, "yum": {"enchant2-devel"}, "brew": {"enchant"}},
		"imagick":   {"apt-get": {"libmagickwand-dev"}, "dnf": {"ImageMagick-devel"}, "yum": {"ImageMagick-devel"}, "brew": {"imagemagick"}},
		"ffi":       {"apt-get": {"libffi-dev"}, "dnf": {"libffi-devel"}, "yum": {"libffi-devel"}, "brew": {"libffi"}},
		"readline":  {"apt-get": {"libreadline-dev"}, "dnf": {"readline-devel"}, "yum": {"readline-devel"}, "brew": {"readline"}},
		"gd":        {"apt-get": {"libpng-dev", "libjpeg-dev", "libwebp-dev", "libfreetype6-dev"}, "dnf": {"libpng-devel", "libjpeg-turbo-devel", "libwebp-devel", "freetype-devel"}, "yum": {"libpng-devel", "libjpeg-turbo-devel", "libwebp-devel", "freetype-devel"}, "brew": {"libpng", "libjpeg", "libwebp", "freetype"}},
	}
	if g, ok := groups[name]; ok {
		return g[pm]
	}
	return nil
}

// PackagePlan 计算当前配置下某组（system-deps / compiler）需要安装的全部包及其状态。
func PackagePlan(cfg config.Config, info system.Info, group string) []PackageStatus {
	installedSet := map[string]bool{}
	if !cfg.DryRun {
		installedSet = system.InstalledPackages(info.PkgManager)
	}
	return PackagePlanWithInstalled(cfg, info, group, installedSet)
}

// PackagePlanWithInstalled 使用预先检测好的已安装包集合计算计划，避免重复 fork 子进程。
func PackagePlanWithInstalled(cfg config.Config, info system.Info, group string, installedSet map[string]bool) []PackageStatus {
	var entries []PackageStatus
	add := func(name, grp, reason string) {
		if name == "" {
			return
		}
		for _, e := range entries {
			if e.Name == name {
				return
			}
		}
		entries = append(entries, PackageStatus{Name: name, Group: grp, Installed: installedSet[name], Reason: reason})
	}
	pm := info.PkgManager
	switch group {
	case string(SystemDeps):
		for _, g := range system.DependencyGroups {
			if g.ID == "cares" || g.ID == "brotli" || g.ID == "zstd" || g.ID == "python-embed" {
				continue
			}
			for _, p := range g.PackagesFor(pm) {
				add(p, g.ID, g.Name)
			}
		}
		for _, flag := range cfg.SwooleOptions {
			grp := ""
			if flag == "--enable-cares" {
				grp = "cares"
			} else if flag == "--enable-brotli" {
				grp = "brotli"
			} else if flag == "--enable-zstd" {
				grp = "zstd"
			}
			if grp == "" {
				continue
			}
			for _, g := range system.DependencyGroups {
				if g.ID == grp {
					for _, p := range g.PackagesFor(pm) {
						add(p, g.ID, flag)
					}
				}
			}
		}
		for _, name := range cfg.DynamicExtensions {
			for _, p := range extensionPackages(pm, name) {
				add(p, "ext:"+name, "ext-"+name)
			}
		}
		if cfg.PHPySelected {
			for _, g := range system.DependencyGroups {
				if g.ID == "python-embed" {
					for _, p := range g.PackagesFor(pm) {
						add(p, g.ID, "phpy")
					}
				}
			}
		}
	case string(Compiler):
		for _, p := range system.CompilerPackages(pm) {
			add(p, "compiler", "compiler")
		}
		if cfg.PHPySelected {
			for _, p := range system.PythonToolPackages(pm) {
				add(p, "python", "phpy")
			}
		}
	}
	return entries
}

// PendingPackages 只返回尚未安装的包名。
func PendingPackages(entries []PackageStatus) []string {
	var out []string
	for _, e := range entries {
		if !e.Installed {
			out = append(out, e.Name)
		}
	}
	return out
}
