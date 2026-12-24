package steps

import (
	"fmt"
	"os"
	"path/filepath"

	"github.com/swoole/typephp/installer/internal/config"
)

// SourcePackages 是清理源码时可选的逻辑项目。
var SourcePackages = []string{"php", "swoole", "phpx", "typephp"}

var sourcePackageDirs = map[string]string{
	"php":     "php-src",
	"swoole":  "swoole-src",
	"phpx":    "phpx",
	"typephp": "typephp",
}

// CleanPHPBuild 删除已经编译好的 PHP 安装目录（如 /opt/typephp/php-8.5）。
func CleanPHPBuild(cfg config.Config) (string, error) {
	dir := filepath.Join(cfg.InstallDir, "php-"+cfg.PHPVersion)
	if err := os.RemoveAll(dir); err != nil {
		return dir, fmt.Errorf("删除 %s 失败: %w", dir, err)
	}
	return dir, nil
}

// CleanSourcesNamed 删除指定逻辑项目的源码目录、压缩包与 sha256 校验文件。
func CleanSourcesNamed(cfg config.Config, names []string) ([]string, error) {
	src := filepath.Join(cfg.InstallDir, "src")
	var removed []string
	for _, name := range names {
		dir, ok := sourcePackageDirs[name]
		if !ok {
			continue
		}
		for _, suffix := range []string{"", ".tar.gz", ".tar.gz.sha256"} {
			path := filepath.Join(src, dir+suffix)
			if err := os.RemoveAll(path); err != nil {
				return removed, fmt.Errorf("删除 %s 失败: %w", path, err)
			}
			removed = append(removed, filepath.Base(path))
		}
	}
	return removed, nil
}
