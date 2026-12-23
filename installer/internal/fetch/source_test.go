package fetch

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func makeTarGz(t *testing.T) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	content := []byte("cmake_minimum_required(VERSION 3.16)\n")
	hdr := &tar.Header{Name: "phpx-2.10.0/CMakeLists.txt", Mode: 0o644, Size: int64(len(content)), Typeflag: tar.TypeReg}
	if err := tw.WriteHeader(hdr); err != nil {
		t.Fatal(err)
	}
	if _, err := tw.Write(content); err != nil {
		t.Fatal(err)
	}
	tw.Close()
	gz.Close()
	return buf.Bytes()
}

func TestEnsureDownloadsCachesArchiveAndSkipsByHash(t *testing.T) {
	payload := makeTarGz(t)
	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		w.Header().Set("Content-Type", "application/gzip")
		_, _ = w.Write(payload)
	}))
	defer srv.Close()
	old := Repos["phpx"]
	Repos["phpx"] = Repo{Name: "phpx", URL: srv.URL + "/phpx.tar.gz", Marker: "CMakeLists.txt"}
	defer func() { Repos["phpx"] = old }()

	base := t.TempDir()
	dir, err := Ensure(base, "phpx", "8.5", "", false, nil)
	if err != nil {
		t.Fatalf("Ensure phpx failed: %v", err)
	}
	if _, err := os.Stat(filepath.Join(dir, "CMakeLists.txt")); err != nil {
		t.Fatalf("expected CMakeLists.txt in %s: %v", dir, err)
	}
	archive := filepath.Join(base, "src", "phpx.tar.gz")
	if _, err := os.Stat(archive); err != nil {
		t.Fatalf("archive should be kept: %v", err)
	}
	if _, err := os.Stat(archive + ".sha256"); err != nil {
		t.Fatalf("hash sidecar should be kept: %v", err)
	}
	if requests != 1 {
		t.Fatalf("expected 1 download, got %d", requests)
	}
	// 第二次调用应命中缓存，不再下载。
	dir2, err := Ensure(base, "phpx", "8.5", "", false, nil)
	if err != nil || dir2 != dir {
		t.Fatalf("cache reuse failed: dir=%s err=%v", dir2, err)
	}
	if requests != 1 {
		t.Fatalf("hash match should skip download, requests=%d", requests)
	}
	// 篡改压缩包后应重新下载。
	if err := os.WriteFile(archive, []byte("corrupted"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := Ensure(base, "phpx", "8.5", "", false, nil); err != nil {
		t.Fatal(err)
	}
	if requests != 2 {
		t.Fatalf("hash mismatch should redownload, requests=%d", requests)
	}
}

// 缓存命中但源码目录残缺（例如上次解压中断）时，应从已缓存压缩包重新解压。
func TestEnsureRepairsIncompleteSourceDir(t *testing.T) {
	payload := makeTarGz(t)
	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		_, _ = w.Write(payload)
	}))
	defer srv.Close()
	old := Repos["phpx"]
	Repos["phpx"] = Repo{Name: "phpx", URL: srv.URL + "/phpx.tar.gz", Marker: "CMakeLists.txt"}
	defer func() { Repos["phpx"] = old }()

	base := t.TempDir()
	dir, err := Ensure(base, "phpx", "8.5", "", false, nil)
	if err != nil {
		t.Fatal(err)
	}
	// 模拟残缺目录 + 残留的 .tmp。
	if err := os.Remove(filepath.Join(dir, "CMakeLists.txt")); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(dir+".tmp", 0o755); err != nil {
		t.Fatal(err)
	}
	dir2, err := Ensure(base, "phpx", "8.5", "", false, nil)
	if err != nil {
		t.Fatalf("Ensure should repair incomplete source: %v", err)
	}
	if dir2 != dir {
		t.Fatalf("unexpected source dir: %s", dir2)
	}
	if _, err := os.Stat(filepath.Join(dir, "CMakeLists.txt")); err != nil {
		t.Fatalf("marker missing after repair: %v", err)
	}
	if requests != 1 {
		t.Fatalf("cached archive should not be redownloaded, requests=%d", requests)
	}
	if _, err := os.Stat(dir + ".tmp"); !os.IsNotExist(err) {
		t.Fatalf("stale .tmp should be removed: %v", err)
	}
}

// 旧目录含不可删除的只读子目录时，应移开旧目录而不是中止安装。
func TestEnsureReplacesDirWithUndeletableEntries(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root can delete read-only directories")
	}
	payload := makeTarGz(t)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write(payload)
	}))
	defer srv.Close()
	old := Repos["phpx"]
	Repos["phpx"] = Repo{Name: "phpx", URL: srv.URL + "/phpx.tar.gz", Marker: "CMakeLists.txt"}
	defer func() { Repos["phpx"] = old }()

	base := t.TempDir()
	dir := filepath.Join(base, "src", "phpx")
	locked := filepath.Join(dir, "libs")
	if err := os.MkdirAll(locked, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(locked, "libphpx.so"), []byte("old"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(locked, 0o500); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		matches, _ := filepath.Glob(filepath.Join(base, "src", "phpx.old-*"))
		for _, oldDir := range matches {
			_ = filepath.Walk(oldDir, func(p string, info os.FileInfo, err error) error {
				if err == nil && info.IsDir() {
					_ = os.Chmod(p, 0o700)
				}
				return nil
			})
			_ = os.RemoveAll(oldDir)
		}
	})

	got, err := Ensure(base, "phpx", "8.5", "", false, nil)
	if err != nil {
		t.Fatalf("Ensure should replace undeletable dir: %v", err)
	}
	if got != dir {
		t.Fatalf("unexpected dir: %s", got)
	}
	if _, err := os.Stat(filepath.Join(dir, "CMakeLists.txt")); err != nil {
		t.Fatalf("marker missing: %v", err)
	}
}

func makePECLTarGz(t *testing.T) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	content := []byte("PHP_ARG_ENABLE(redis, redis support, [Enable redis support])\n")
	hdr := &tar.Header{Name: "redis-6.2.0/config.m4", Mode: 0o644, Size: int64(len(content)), Typeflag: tar.TypeReg}
	if err := tw.WriteHeader(hdr); err != nil {
		t.Fatal(err)
	}
	if _, err := tw.Write(content); err != nil {
		t.Fatal(err)
	}
	tw.Close()
	gz.Close()
	return buf.Bytes()
}

func TestEnsurePECLDownloadsExtractsAndCaches(t *testing.T) {
	payload := makePECLTarGz(t)
	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		if r.URL.Path != "/get/redis" {
			t.Errorf("unexpected PECL URL: %s", r.URL.Path)
		}
		_, _ = w.Write(payload)
	}))
	defer srv.Close()
	oldURL := peclBaseURL
	peclBaseURL = srv.URL
	defer func() { peclBaseURL = oldURL }()

	base := t.TempDir()
	dir, err := EnsurePECL(base, "redis", "", false, nil)
	if err != nil {
		t.Fatalf("EnsurePECL failed: %v", err)
	}
	if _, err := os.Stat(filepath.Join(dir, "config.m4")); err != nil {
		t.Fatalf("expected config.m4 in %s: %v", dir, err)
	}
	if _, err := os.Stat(filepath.Join(base, "src", "pecl", "redis.tgz")); err != nil {
		t.Fatalf("PECL archive not kept: %v", err)
	}
	if _, err := EnsurePECL(base, "redis", "", false, nil); err != nil {
		t.Fatal(err)
	}
	if requests != 1 {
		t.Fatalf("cache should skip download, requests=%d", requests)
	}
}

func TestEnsureComposerDownloadsAndCaches(t *testing.T) {
	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		_, _ = w.Write([]byte("<?php // composer.phar"))
	}))
	defer srv.Close()
	old := composerURL
	composerURL = srv.URL + "/composer.phar"
	defer func() { composerURL = old }()

	base := t.TempDir()
	path, err := EnsureComposer(base, "", false, nil)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(path); err != nil {
		t.Fatalf("composer.phar missing: %v", err)
	}
	if _, err := EnsureComposer(base, "", false, nil); err != nil {
		t.Fatal(err)
	}
	if requests != 1 {
		t.Fatalf("cached composer.phar should skip download, requests=%d", requests)
	}
}

func TestDownloadRetriesUpToThreeTimes(t *testing.T) {
	oldDelay := retryDelay
	retryDelay = time.Millisecond
	defer func() { retryDelay = oldDelay }()

	payload := makePECLTarGz(t)
	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		if requests < 3 {
			w.WriteHeader(http.StatusInternalServerError)
			return
		}
		_, _ = w.Write(payload)
	}))
	defer srv.Close()

	retries := 0
	dest := filepath.Join(t.TempDir(), "phpx.tar.gz")
	if err := download(srv.URL, dest, "", func(int, error) { retries++ }); err != nil {
		t.Fatalf("expected third attempt to succeed: %v", err)
	}
	if requests != 3 || retries != 2 {
		t.Fatalf("expected 3 requests and 2 retries, got %d / %d", requests, retries)
	}
	if _, err := os.Stat(dest); err != nil {
		t.Fatalf("downloaded file missing: %v", err)
	}
}

func TestDownloadStopsAfterThreeAttempts(t *testing.T) {
	oldDelay := retryDelay
	retryDelay = time.Millisecond
	defer func() { retryDelay = oldDelay }()

	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests++
		w.WriteHeader(http.StatusInternalServerError)
	}))
	defer srv.Close()

	dest := filepath.Join(t.TempDir(), "phpx.tar.gz")
	if err := download(srv.URL, dest, "", nil); err == nil {
		t.Fatal("expected error after 3 failed attempts")
	}
	if requests != 3 {
		t.Fatalf("expected 3 attempts, got %d", requests)
	}
	if _, err := os.Stat(dest); !os.IsNotExist(err) {
		t.Fatal("incomplete temp file should be removed")
	}
}

func TestEnsureDryRunDoesNotDownload(t *testing.T) {
	base := t.TempDir()
	dir, err := Ensure(base, "php-src", "8.5", "", true, nil)
	if err != nil {
		t.Fatalf("dry-run Ensure failed: %v", err)
	}
	if dir != filepath.Join(base, "src", "php-src") {
		t.Fatalf("unexpected dry-run dir: %s", dir)
	}
	if _, err := os.Stat(dir); !os.IsNotExist(err) {
		t.Fatal("dry-run should not create source dir")
	}
}
