package fetch

import (
	"archive/tar"
	"crypto/sha256"
	"encoding/hex"
	"compress/gzip"
	"errors"
	"fmt"
	"io"
	"encoding/json"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/swoole/typephp/installer/internal/i18n"
)

// Repo 描述一个从网络拉取的源码仓库。
type Repo struct {
	Name   string
	URL    string // 可含 %s 占位符，替换为 PHP 版本
	Marker string // 用于校验解压完整性的关键文件（相对源码根目录）
}

// Repos 是 tpi 所需的全部源码仓库；php-src 按所选 PHP 版本选择分支。
var Repos = map[string]Repo{
	"php-src":    {Name: "php-src", URL: "https://www.php.net/distributions/php-%s.tar.gz", Marker: "configure"},
	"phpx":       {Name: "phpx", URL: "https://github.com/swoole/phpx/archive/refs/heads/master.tar.gz", Marker: "CMakeLists.txt"},
	"swoole-src": {Name: "swoole-src", URL: "https://github.com/swoole/swoole-src/archive/refs/heads/master.tar.gz", Marker: "config.m4"},
	"phpy":       {Name: "phpy", URL: "https://github.com/swoole/phpy/archive/refs/heads/main.tar.gz", Marker: "CMakeLists.txt"},
	"typephp":    {Name: "typephp", URL: "https://github.com/swoole/typephp/archive/refs/heads/master.tar.gz", Marker: "bin/tpc.php"},
}

// Ensure 确保源码已下载到 <installDir>/src/<name>；已存在则直接复用。
func Ensure(installDir, name, phpVersion, proxy string, dryRun bool, emit func(string)) (string, error) {
	repo, ok := Repos[name]
	if !ok {
		return "", errors.New(i18n.T("err.unknown_source", name))
	}
	dest := filepath.Join(installDir, "src", name)
	if dryRun {
		return dest, nil
	}
	var rawURL string
	if name == "php-src" {
		var err error
		rawURL, err = phpNetTarballURL(phpVersion, proxy)
		if err != nil {
			return "", err
		}
	} else {
		rawURL = repoURL(repo, phpVersion)
	}
	return ensureArchive(
		filepath.Join(installDir, "src", name+".tar.gz"),
		dest, rawURL, repo.Marker, proxy, name,
		i18n.T("status.fetch_source", name, rawURL),
		"err.fetch_source", "err.extract_source", emit,
	)
}

// peclBaseURL 是 PECL 下载地址前缀，测试可替换。
var peclBaseURL = "https://pecl.php.net"

// EnsurePECL 从 pecl.php.net 下载并解压扩展源码到 <installDir>/src/pecl/<name>。
func EnsurePECL(installDir, name, proxy string, dryRun bool, emit func(string)) (string, error) {
	dest := filepath.Join(installDir, "src", "pecl", name)
	if dryRun {
		return dest, nil
	}
	rawURL := peclBaseURL + "/get/" + url.PathEscape(name)
	return ensureArchive(
		dest+".tgz",
		dest, rawURL, "config.m4", proxy, "pecl:"+name,
		i18n.T("status.fetch_pecl", name, rawURL),
		"err.fetch_pecl", "err.fetch_pecl", emit,
	)
}

// composerURL 是 composer.phar 下载地址，测试可替换。
var composerURL = "https://getcomposer.org/download/latest-stable/composer.phar"

// EnsureComposer 下载 composer.phar 到 <installDir>/src/composer.phar，已存在则复用。
func EnsureComposer(installDir, proxy string, dryRun bool, emit func(string)) (string, error) {
	dest := filepath.Join(installDir, "src", "composer.phar")
	if dryRun {
		return dest, nil
	}
	if info, err := os.Stat(dest); err == nil && info.Size() > 0 {
		return dest, nil
	}
	if emit != nil {
		emit(i18n.T("status.fetch_composer", composerURL))
	}
	if err := os.MkdirAll(filepath.Dir(dest), 0o755); err != nil {
		return "", err
	}
	tmp := dest + ".tmp"
	if err := download(composerURL, tmp, proxy, nil); err != nil {
		os.Remove(tmp)
		return "", errors.New(i18n.T("err.fetch_composer", err))
	}
	if err := os.Remove(dest); err != nil && !os.IsNotExist(err) {
		os.Remove(tmp)
		return "", err
	}
	if err := os.Rename(tmp, dest); err != nil {
		os.Remove(tmp)
		return "", err
	}
	return dest, nil
}

func ensureArchive(archive, dest, rawURL, marker, proxy, label, fetchMsg, errFetchKey, errExtractKey string, emit func(string)) (string, error) {
	if emit != nil {
		emit(fetchMsg)
	}
	hashFile := archive + ".sha256"
	if err := os.MkdirAll(filepath.Dir(archive), 0o755); err != nil {
		return "", err
	}
	needDownload := true
	if info, err := os.Stat(archive); err == nil && info.Size() > 0 {
		if expected, err := os.ReadFile(hashFile); err == nil {
			if actual, err := sha256File(archive); err == nil && strings.TrimSpace(string(expected)) == actual {
				needDownload = false
				if emit != nil {
					emit(i18n.T("status.source_cached", label))
				}
			}
		}
	}
	if needDownload {
		tmp := archive + ".tmp"
		if err := download(rawURL, tmp, proxy, func(attempt int, derr error) {
			if emit != nil {
				emit(i18n.T("status.retry_download", label, attempt, maxDownloadAttempts, derr))
			}
		}); err != nil {
			return "", errors.New(i18n.T(errFetchKey, label, err))
		}
		sum, err := sha256File(tmp)
		if err != nil {
			os.Remove(tmp)
			return "", err
		}
		if err := os.Remove(archive); err != nil && !os.IsNotExist(err) {
			os.Remove(tmp)
			return "", err
		}
		if err := os.Rename(tmp, archive); err != nil {
			os.Remove(tmp)
			return "", err
		}
		if err := os.WriteFile(hashFile, []byte(sum+"\n"), 0o644); err != nil {
			return "", err
		}
	}
	complete := func() bool {
		if marker == "" {
			return isDir(dest) && !isEmptyDir(dest)
		}
		return isFile(filepath.Join(dest, marker))
	}
	if !needDownload && complete() {
		_ = os.RemoveAll(dest + ".tmp")
		return dest, nil
	}
	tmp := dest + ".tmp"
	_ = os.RemoveAll(tmp)
	if err := extractStripOne(archive, tmp); err != nil {
		return "", errors.New(i18n.T(errExtractKey, label, err))
	}
	if marker != "" && !isFile(filepath.Join(tmp, marker)) {
		_ = os.RemoveAll(tmp)
		return "", fmt.Errorf("archive %s lacks %s", label, marker)
	}
	if err := os.RemoveAll(dest); err != nil {
		// 旧目录可能含 root 属主的编译残留而无法删除；只需父目录可写即可移开。
		backup := fmt.Sprintf("%s.old-%d", dest, time.Now().UnixNano())
		if rerr := os.Rename(dest, backup); rerr != nil {
			_ = os.RemoveAll(tmp)
			return "", fmt.Errorf("replace %s: %w (remove: %v)", dest, rerr, err)
		}
	}
	if err := os.Rename(tmp, dest); err != nil {
		return "", err
	}
	return dest, nil
}

func isDir(path string) bool {
	info, err := os.Stat(path)
	return err == nil && info.IsDir()
}

func isFile(path string) bool {
	info, err := os.Stat(path)
	return err == nil && info.Mode().IsRegular()
}

func repoURL(repo Repo, phpVersion string) string {
	raw := repo.URL
	if strings.Contains(raw, "%s") {
		raw = fmt.Sprintf(raw, phpVersion)
	}
	if mirror := os.Getenv("TPI_GITHUB_MIRROR"); mirror != "" {
		return strings.TrimRight(mirror, "/") + "/" + strings.TrimPrefix(strings.TrimPrefix(raw, "https://"), "http://")
	}
	return raw
}

func isEmptyDir(dir string) bool {
	entries, err := os.ReadDir(dir)
	return err != nil || len(entries) == 0
}

func proxyTransport(proxy string) (*http.Transport, error) {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	if proxy != "" {
		u, err := url.Parse(proxy)
		if err != nil {
			return nil, err
		}
		transport.Proxy = http.ProxyURL(u)
	}
	return transport, nil
}

const maxDownloadAttempts = 3

var retryDelay = time.Second

// download 下载文件，网络抖动时最多重试 3 次。
func download(rawURL, dest, proxy string, onRetry func(int, error)) error {
	transport, err := proxyTransport(proxy)
	if err != nil {
		return err
	}
	client := &http.Client{Timeout: 30 * time.Minute, Transport: transport}
	var lastErr error
	for attempt := 1; attempt <= maxDownloadAttempts; attempt++ {
		lastErr = downloadOnce(client, rawURL, dest)
		if lastErr == nil {
			return nil
		}
		_ = os.Remove(dest)
		if attempt < maxDownloadAttempts {
			if onRetry != nil {
				onRetry(attempt, lastErr)
			}
			time.Sleep(time.Duration(attempt) * retryDelay)
		}
	}
	return lastErr
}

func downloadOnce(client *http.Client, rawURL, dest string) error {
	resp, err := client.Get(rawURL)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	f, err := os.Create(dest)
	if err != nil {
		return err
	}
	defer f.Close()
	_, err = io.Copy(f, resp.Body)
	return err
}

// extractStripOne 解压 tar.gz 并去掉 GitHub 归档的顶层目录（<repo>-<ref>/）。
func extractStripOne(archive, dest string) error {
	f, err := os.Open(archive)
	if err != nil {
		return err
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return err
	}
	defer gz.Close()
	tr := tar.NewReader(gz)
	if err := os.MkdirAll(dest, 0o755); err != nil {
		return err
	}
	for {
		hdr, err := tr.Next()
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
		// 去掉第一层路径分量。
		parts := strings.SplitN(filepath.ToSlash(filepath.Clean(hdr.Name)), "/", 2)
		if len(parts) < 2 || parts[1] == "" {
			continue
		}
		rel := filepath.FromSlash(parts[1])
		target := filepath.Join(dest, rel)
		if filepath.IsAbs(rel) || strings.HasPrefix(rel, "..") {
			return fmt.Errorf("unsafe archive path: %s", hdr.Name)
		}
		switch hdr.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(target, 0o755); err != nil {
				return err
			}
		case tar.TypeReg:
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			out, err := os.OpenFile(target, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, os.FileMode(hdr.Mode)&0o777)
			if err != nil {
				return err
			}
			_, err = io.Copy(out, tr)
			cerr := out.Close()
			if err != nil {
				return err
			}
			if cerr != nil {
				return cerr
			}
		case tar.TypeSymlink:
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			_ = os.Remove(target)
			if err := os.Symlink(hdr.Linkname, target); err != nil {
				return err
			}
		}
	}
}

// phpNetTarballURL 通过 php.net 官方发布 API 获取指定主次版本的最新源码包地址。
func phpNetTarballURL(phpVersion, proxy string) (string, error) {
	transport, err := proxyTransport(proxy)
	if err != nil {
		return "", err
	}
	api := "https://www.php.net/releases/index.php?json&version=" + url.QueryEscape(phpVersion)
	client := &http.Client{Timeout: 30 * time.Second, Transport: transport}
	var lastErr error
	for attempt := 1; attempt <= maxDownloadAttempts; attempt++ {
		var release struct {
			Version string `json:"version"`
		}
		lastErr = func() error {
			resp, err := client.Get(api)
			if err != nil {
				return fmt.Errorf("查询 php.net 发布信息失败: %w", err)
			}
			defer resp.Body.Close()
			if resp.StatusCode != http.StatusOK {
				return fmt.Errorf("查询 php.net 发布信息失败: HTTP %d", resp.StatusCode)
			}
			if err := json.NewDecoder(resp.Body).Decode(&release); err != nil || release.Version == "" {
				return fmt.Errorf("解析 php.net 发布信息失败: %v", err)
			}
			return nil
		}()
		if lastErr == nil {
			return "https://www.php.net/distributions/php-" + release.Version + ".tar.gz", nil
		}
		if attempt < maxDownloadAttempts {
			time.Sleep(time.Duration(attempt) * retryDelay)
		}
	}
	return "", lastErr
}

// sha256File 计算文件 SHA256 十六进制摘要。
func sha256File(path string) (string, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}
