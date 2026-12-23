package steps

import (
	"bufio"
	"context"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/i18n"
	"github.com/swoole/typephp/installer/internal/system"
)

// Status 表示组件执行状态。
type Status int

const (
	Pending Status = iota
	Running
	Done
	Failed
	Skipped
)

// Event 由执行器发往 TUI 的进度消息。
type Event struct {
	StepID ID
	Status Status
	Line   string
	Err    error
}

// Runner 负责按组件顺序执行安装命令，并把输出流式回传。
type Runner struct {
	Cfg          config.Config
	Info         system.Info
	SudoPassword string
	emit         func(Event)
	mu      sync.Mutex
	cancelled bool
}

// NewRunner 创建执行器。
func NewRunner(cfg config.Config, info system.Info, emit func(Event)) *Runner {
	return &Runner{Cfg: cfg, Info: info, emit: emit}
}

// Cancel 请求停止后续步骤。
func (r *Runner) Cancel() {
	r.mu.Lock()
	r.cancelled = true
	r.mu.Unlock()
}

func (r *Runner) emitter(id ID) func(string) {
	return func(msg string) { r.log(id, msg) }
}

func (r *Runner) log(id ID, msg string) {
	if r.emit != nil {
		r.emit(Event{StepID: id, Status: Running, Line: msg})
	}
}

// Command 以当前用户执行一条命令，输出逐行回传。
func (r *Runner) Command(ctx context.Context, id ID, argv []string, dir string) error {
	return r.run(ctx, id, argv, dir, false, false, "", nil)
}

// CommandWithEnv 以当前用户执行一条命令，并附加指定环境变量。
func (r *Runner) CommandWithEnv(ctx context.Context, id ID, argv []string, dir string, extraEnv []string) error {
	return r.run(ctx, id, argv, dir, false, false, "", extraEnv)
}

// RootCommand 执行需要提权的命令（make install 等）。
func (r *Runner) RootCommand(ctx context.Context, id ID, argv []string, dir string) error {
	return r.run(ctx, id, argv, dir, true, false, "", nil)
}

// PackageCommand 执行系统包管理命令，按 PkgProxy 决定是否传递代理。
func (r *Runner) PackageCommand(ctx context.Context, id ID, argv []string, dir string, extraEnv []string) error {
	return r.run(ctx, id, argv, dir, true, true, "", extraEnv)
}

// RootWriteFile 在需要提权时覆盖写入文件；内容经 stdin 传给 tee，避免 shell 注入。
func (r *Runner) RootWriteFile(ctx context.Context, id ID, path, content string) error {
	argv := []string{"sh", "-c", `mkdir -p "$1" && tee "$2" >/dev/null`, "sh", filepath.Dir(path), path}
	return r.run(ctx, id, argv, "", true, false, content, nil)
}

// proxyEnv 返回供 curl / git / brew 等子进程使用的代理环境变量。
func (r *Runner) proxyEnv() []string {
	if r.Cfg.Proxy == "" {
		return nil
	}
	p := r.Cfg.Proxy
	return []string{
		"HTTP_PROXY=" + p,
		"HTTPS_PROXY=" + p,
		"ALL_PROXY=" + p,
		"http_proxy=" + p,
		"https_proxy=" + p,
		"all_proxy=" + p,
		"NO_PROXY=localhost,127.0.0.1,::1",
		"no_proxy=localhost,127.0.0.1,::1",
	}
}

func (r *Runner) run(ctx context.Context, id ID, argv []string, dir string, root, pkg bool, stdinExtra string, extraEnv []string) error {
	if len(argv) == 0 {
		return nil
	}
	useSudo := root && r.Info.UseSudo && !r.Cfg.NoSudo && r.Info.HasTool("sudo")
	proxyEnv := r.proxyEnv()
	if pkg && !r.Cfg.PkgProxy {
		proxyEnv = nil
	}
	execArgv := argv
	if useSudo {
		prefix := []string{"sudo", "-S", "-p", ""}
		if len(proxyEnv) > 0 {
			// sudo 默认 env_reset 会清除代理变量，用 env 显式透传。
			prefix = append(prefix, "env")
			prefix = append(prefix, proxyEnv...)
		}
		execArgv = append(prefix, argv...)
	}
	// 日志显示 sudo 前缀但不显示代理环境变量，避免代理凭据写入日志。
	displayArgv := argv
	if useSudo {
		displayArgv = append([]string{"sudo", "-S", "-p", ""}, argv...)
	}
	r.log(id, i18n.T("status.cmd", strings.Join(append(append([]string{}, extraEnv...), displayArgv...), " ")))
	if r.Cfg.DryRun {
		return nil
	}
	cmd := exec.CommandContext(ctx, execArgv[0], execArgv[1:]...)
	cmd.Dir = dir
	stdin := stdinExtra
	if useSudo {
		stdin = r.SudoPassword + "\n" + stdinExtra
	}
	if stdin != "" {
		cmd.Stdin = strings.NewReader(stdin)
	}
	jobs := strconv.Itoa(r.Cfg.Jobs)
	cmd.Env = append(os.Environ(),
		"DEBIAN_FRONTEND=noninteractive",
		"MAKEFLAGS=-j"+jobs,
		"CMAKE_BUILD_PARALLEL_LEVEL="+jobs,
	)
	cmd.Env = append(cmd.Env, extraEnv...)
	cmd.Env = append(cmd.Env, proxyEnv...)
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		return err
	}
	cmd.Stderr = cmd.Stdout
	if err := cmd.Start(); err != nil {
		return err
	}
	scanner := bufio.NewScanner(stdout)
	scanner.Buffer(make([]byte, 64*1024), 1024*1024)
	for scanner.Scan() {
		r.log(id, scanner.Text())
	}
	if err := scanner.Err(); err != nil && err != io.EOF {
		_ = cmd.Wait()
		return err
	}
	return cmd.Wait()
}

// JobsArg 返回 --job 参数值（用于 tpc 自举）。
func (r *Runner) JobsArg() string { return strconv.Itoa(r.Cfg.Jobs) }

// JobsFlag 返回 make 的并行参数（如 -j8）。
func (r *Runner) JobsFlag() string { return "-j" + r.JobsArg() }

// runCapture 执行简单命令并返回标准输出。
func runCapture(name string, args ...string) (string, error) {
	out, err := exec.Command(name, args...).Output()
	return strings.TrimSpace(string(out)), err
}

// EnsureDir 确保目录存在。
func (r *Runner) EnsureDir(path string) error {
	if r.Cfg.DryRun {
		return nil
	}
	return os.MkdirAll(path, 0o755)
}
