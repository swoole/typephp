package main

import (
	"context"
	"flag"
	"fmt"
	"os"
	"runtime"

	tea "github.com/charmbracelet/bubbletea"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/i18n"
	"github.com/swoole/typephp/installer/internal/logfile"
	"github.com/swoole/typephp/installer/internal/steps"
	"github.com/swoole/typephp/installer/internal/system"
	"github.com/swoole/typephp/installer/internal/tui"
)

var version = "dev"

func main() {
	showVersion := flag.Bool("version", false, "显示版本 / show version")
	dryRun := flag.Bool("dry-run", false, "仅打印将要执行的命令 / dry run")
	yes := flag.Bool("yes", false, "非交互模式，安装全部组件 / non-interactive")
	noSudo := flag.Bool("no-sudo", false, "不使用 sudo")
	job := flag.Int("job", 0, "编译并行度，默认 nproc / build parallelism, default nproc")
	lang := flag.String("lang", "", "语言: zh / en")
	phpVersion := flag.String("php-version", "", "PHP 版本: 8.4 / 8.5 / 8.6")
	zts := flag.Bool("zts", false, "启用 ZTS PHP (--enable-zts)")
	flag.Parse()

	if *showVersion {
		fmt.Println("tpi", version)
		return
	}
	logger := logfile.Open()
	defer logger.Close()
	tui.SetLogger(logger)
	logger.Printf("BOOT", "tpi %s os=%s arch=%s", version, runtime.GOOS, runtime.GOARCH)
	if runtime.GOOS == "windows" {
		fmt.Fprintln(os.Stderr, i18n.T("err.windows"))
		os.Exit(1)
	}
	if runtime.GOOS != "linux" && runtime.GOOS != "darwin" {
		fmt.Fprintln(os.Stderr, i18n.T("err.unsupported_os", runtime.GOOS))
		os.Exit(1)
	}

	i18n.Set(i18n.Detect())
	if *lang != "" {
		i18n.Set(i18n.Lang(*lang))
	}
	cfg := config.Load()
	cfg.DryRun = *dryRun
	cfg.NonInteractive = *yes
	cfg.NoSudo = *noSudo
	if *job > 0 {
		cfg.Jobs = *job
	}
	if *phpVersion != "" {
		cfg.PHPVersion = *phpVersion
	}
	sc, err := config.LoadSaved()
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	cfg.ApplySaved(sc)
	if *zts {
		cfg.ZTS = true
		cfg.EnableSwooleThread()
	}
	info := system.Detect()
	logger.Printf("CONFIG", "dir=%s php=%s zts=%v jobs=%d swoole=%v dry_run=%v log=%s",
		cfg.InstallDir, cfg.PHPVersion, cfg.ZTS, cfg.Jobs, cfg.SwooleEnabled, cfg.DryRun, logger.Path())

	if cfg.NonInteractive {
		cfg.PHPySelected = true
		logger.Printf("BATCH", "starting non-interactive install")
		if err := runBatch(cfg, info); err != nil {
			logger.Printf("BATCH", "failed: %v", err)
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		logger.Printf("BATCH", "finished")
		return
	}
	p := tea.NewProgram(tui.New(cfg, info, sc), tea.WithAltScreen(), tea.WithMouseCellMotion())
	if _, err := p.Run(); err != nil {
		logger.Printf("UI", "program error: %v", err)
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	logger.Printf("UI", "exited")
}

func runBatch(cfg config.Config, info system.Info) error {
	runner := steps.NewRunner(cfg, info, func(ev steps.Event) {
		if ev.Line != "" {
			fmt.Println(ev.Line)
		}
		switch ev.Status {
		case steps.Done:
			fmt.Println(i18n.T("ok.batch", ev.StepID))
		case steps.Failed:
			fmt.Println(i18n.T("fail.batch", ev.StepID, ev.Err))
		}
	})
	for _, s := range steps.Catalog() {
		if err := steps.Install(context.Background(), runner, s.ID); err != nil {
			return err
		}
	}
	return nil
}
