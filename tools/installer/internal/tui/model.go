package tui

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/charmbracelet/bubbles/spinner"
	"github.com/charmbracelet/bubbles/viewport"
	tea "github.com/charmbracelet/bubbletea"
	"github.com/charmbracelet/lipgloss"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/i18n"
	"github.com/swoole/typephp/installer/internal/logfile"
	"github.com/swoole/typephp/installer/internal/logstore"
	"github.com/swoole/typephp/installer/internal/steps"
	"github.com/swoole/typephp/installer/internal/system"
)

var logger *logfile.Logger

// SetLogger 设置操作日志文件（不记录 sudo 密码）。
func SetLogger(l *logfile.Logger) { logger = l }

func logUI(format string, args ...any) {
	if logger != nil {
		logger.Printf("UI", format, args...)
	}
}

type phase int

const (
	phaseSelect phase = iota
	phaseConfirm
	phaseSudo
	phaseInstall
	phaseDone
)

type focus int

const (
	focusSidebar focus = iota
	focusMain
)

const (
	topHeight          = 3 // Top 抬头区：上边框 + 内容 + 下边框
	sidebarOptionCount = 3 // 配置选项：安装路径 / 代理 / 并发
	confirmButtonCount = 3 // 确认页按钮：确定开始 / 清理 PHP / 清理源码
	memLogLimit        = 1000
	logFlushBatch      = 200
	extMinColWidth     = 13
	extContentX        = 34
)

// extLayout 根据 main 面板可用宽度计算扩展列表列数与列宽，避免超出面板导致换行。
func (m Model) extLayout() (cols, colWidth int) {
	mainW := max(30, m.width-32-5)
	contentW := mainW - 4
	cols = contentW / extMinColWidth
	if cols < 1 {
		cols = 1
	}
	if cols > 5 {
		cols = 5
	}
	colWidth = contentW / cols
	return cols, colWidth
}

// extDynamicAbsY 返回动态扩展第一行的绝对屏幕 y 坐标。
func (m Model) extDynamicAbsY() int {
	cols, _ := m.extLayout()
	staticRows := (len(config.StaticExtensionNamesForConfig(m.cfg)) + cols - 1) / cols
	return 5 + staticRows + topHeight
}

func (m Model) dynamicExtensions() []config.DynamicExtension {
	return config.DynamicExtensionsForVersion(m.cfg.PHPVersion)
}

type rowKind int

const (
	rowRadio rowKind = iota
	rowZTSCheck
	rowToggle
	rowLocked
	rowInfo
	rowInstalled
	rowPending
	rowOption
	rowPhpyCheck
	rowPkgProxy
)

type optionID string

const (
	optPath  optionID = "path"
	optProxy optionID = "proxy"
	optJobs  optionID = "jobs"
)

type actionID string

const (
	actInstall actionID = "install"
	actQuit    actionID = "quit"
)

type leftItem struct {
	isOption bool
	isAction bool
	compID   steps.ID
	optID    optionID
	actID    actionID
}

func (m Model) leftItems() []leftItem {
	items := make([]leftItem, 0, len(m.catalog)+5)
	items = append(items,
		leftItem{isOption: true, optID: optPath},
		leftItem{isOption: true, optID: optProxy},
		leftItem{isOption: true, optID: optJobs},
	)
	for _, s := range m.catalog {
		items = append(items, leftItem{compID: s.ID})
	}
	items = append(items,
		leftItem{isAction: true, actID: actInstall},
		leftItem{isAction: true, actID: actQuit},
	)
	return items
}

func (m Model) currentItem() leftItem {
	items := m.leftItems()
	if m.cursor < 0 || m.cursor >= len(items) {
		return leftItem{}
	}
	return items[m.cursor]
}

func (m Model) currentCatalogStep() steps.Step {
	it := m.currentItem()
	if it.isOption || it.isAction {
		return steps.Step{}
	}
	for _, s := range m.catalog {
		if s.ID == it.compID {
			return s
		}
	}
	return steps.Step{}
}

func (m Model) currentComponent() steps.ID {
	return m.currentCatalogStep().ID
}

func (m Model) actionLabel(id actionID) string {
	switch id {
	case actInstall:
		return i18n.T("act.install")
	case actQuit:
		return i18n.T("act.quit")
	}
	return ""
}

func (m Model) actionHint(id actionID) string {
	switch id {
	case actInstall:
		return i18n.T("act.install_hint")
	case actQuit:
		return i18n.T("act.quit_hint")
	}
	return ""
}

func (m Model) optionLabel(id optionID) string {
	switch id {
	case optPath:
		return i18n.T("opt.install_path")
	case optProxy:
		return i18n.T("opt.proxy")
	case optJobs:
		return i18n.T("opt.jobs")
	}
	return ""
}

func (m Model) optionValue(id optionID) string {
	switch id {
	case optPath:
		return m.cfg.InstallDir
	case optProxy:
		if m.cfg.Proxy == "" {
			return i18n.T("opt.proxy_none")
		}
		return m.cfg.Proxy
	case optJobs:
		return strconv.Itoa(m.cfg.Jobs)
	}
	return ""
}

// mainRow 是 main 区域的一行配置。
type mainRow struct {
	label  string
	value  string
	kind   rowKind
	flag   string
	locked bool
	reason string
}

// installedMsg 承载后台一次性的系统包安装状态检测结果。
type installedMsg map[string]bool

// pythonMsg 承载后台一次性的 Python 开发环境检测结果。
type pythonMsg system.PythonInfo

// Model 实现 Bubble Tea 多面板清单模型：左侧 sidebar 冻结，右侧 main 显示上下文配置。
type Model struct {
	cfg        config.Config
	info       system.Info
	catalog    []steps.Step
	selected   map[steps.ID]bool
	status     map[steps.ID]steps.Status
	swooleOn   map[string]bool
	extOn      map[string]bool
	plans       map[string][]steps.PackageStatus
	installed   map[string]bool
	installedCh chan map[string]bool
	pythonCh    chan system.PythonInfo
	pythonInfo  system.PythonInfo
	phpVerIdx   int
	cursor     int
	mainCursor int
	mainOffset int
	logOffset     int // 原始日志行索引（0 = 最早一行）
	logFollow     bool
	logStore      *logstore.Store
	confirmOffset   int
	confirmButton   int
	confirmClean    string
	confirmMessage  string
	cleanItems      []string
	cleanCursor     int
	cleanSelected   map[string]bool
	phaseStart    map[steps.ID]time.Time
	phaseElapsed  map[steps.ID]time.Duration
	installStart  time.Time
	focus         focus
	phase      phase
	logs       []string
	viewport   viewport.Model
	spinner    spinner.Model
	events     chan steps.Event
	cancel     context.CancelFunc
	width      int
	height     int
	quitting     bool
	phpyEnabled  bool
	editing      bool
	fieldInput   string
	sudoPrompt   bool
	sudoPass     string
	sudoRequired bool
	errCount     int
}

// New 创建 TUI 模型。
func New(cfg config.Config, info system.Info, saved config.SavedConfig) Model {
	sp := spinner.New()
	sp.Spinner = spinner.Dot
	sp.Style = lipgloss.NewStyle().Foreground(colorAccent)
	catalog := steps.Catalog()
	installedCh := make(chan map[string]bool, 1)
	go func() {
		installedCh <- system.InstalledPackages(info.PkgManager)
	}()
	pythonCh := make(chan system.PythonInfo, 1)
	go func() {
		pythonCh <- system.DetectPython()
	}()
	m := Model{
		cfg:       cfg,
		info:      info,
		catalog:   catalog,
		selected:  make(map[steps.ID]bool),
		status:    make(map[steps.ID]steps.Status),
		swooleOn:  make(map[string]bool),
		extOn:     make(map[string]bool),
		plans:        make(map[string][]steps.PackageStatus),
		installed:    make(map[string]bool),
		phaseStart:   make(map[steps.ID]time.Time),
		phaseElapsed: make(map[steps.ID]time.Duration),
		installedCh: installedCh,
		pythonCh:    pythonCh,
		viewport:    viewport.New(60, 6),
		spinner:   sp,
		phpVerIdx: indexOf(config.PHPVersions, cfg.PHPVersion),
	}
	for _, s := range catalog {
		m.selected[s.ID] = s.ID != steps.PHPy // phpy 默认不选中
		m.status[s.ID] = steps.Pending
	}
	m.cfg.PHPySelected = m.selected[steps.PHPy]
	for _, opt := range config.SwooleOptionsForOS(info.OS) {
		m.swooleOn[opt.Flag] = opt.DefaultOn
	}
	for _, flag := range cfg.SwooleOptions {
		m.swooleOn[flag] = true
	}
	for _, name := range cfg.DynamicExtensions {
		m.extOn[name] = true
	}
	if cfg.ZTS {
		m.swooleOn["--enable-swoole-thread"] = true
	}
	return m
}

func containsString(list []string, v string) bool {
	for _, x := range list {
		if x == v {
			return true
		}
	}
	return false
}

// save 持久化当前界面配置与勾选状态。
func (m Model) save() {
	var ids []string
	if m.phpyEnabled {
		ids = append(ids, string(steps.PHPy))
	}
	_ = config.Save(m.cfg, ids)
}

func indexOf(list []string, v string) int {
	for i, x := range list {
		if x == v {
			return i
		}
	}
	return 0
}

// Init 实现 tea.Model。
func (m Model) Init() tea.Cmd {
	return tea.Batch(m.spinner.Tick, m.waitInstalled, m.waitPython)
}

func (m Model) waitPython() tea.Msg {
	if m.pythonCh == nil {
		return nil
	}
	return pythonMsg(<-m.pythonCh)
}

func (m Model) waitInstalled() tea.Msg {
	if m.installedCh == nil {
		return nil
	}
	return installedMsg(<-m.installedCh)
}

// Update 实现 tea.Model。
func (m Model) Update(msg tea.Msg) (tea.Model, tea.Cmd) {
	switch msg := msg.(type) {
	case installedMsg:
		m.installed = map[string]bool(msg)
		m.plans = make(map[string][]steps.PackageStatus)
		return m, nil

	case pythonMsg:
		m.pythonInfo = system.PythonInfo(msg)
		return m, nil

	case tea.WindowSizeMsg:
		m.width, m.height = msg.Width, msg.Height
		m.viewport.Width = max(30, m.width-37)
		m.viewport.Height = max(2, m.logHeight()-3)
		m.viewport.SetContent(m.logText())
		return m, nil

	case steps.Event:
		if msg.Line != "" {
			m.appendLog(msg.Line)
			logUI("[%s] %s", msg.StepID, stripANSI(msg.Line))
		}
		if msg.Status == steps.Running && m.phaseStart[msg.StepID].IsZero() {
			m.phaseStart[msg.StepID] = time.Now()
		}
		if msg.Status == steps.Done || msg.Status == steps.Failed {
			if start := m.phaseStart[msg.StepID]; !start.IsZero() {
				m.phaseElapsed[msg.StepID] = time.Since(start)
				delete(m.phaseStart, msg.StepID)
			}
		}
		m.status[msg.StepID] = msg.Status
		if msg.Status == steps.Failed {
			m.errCount++
			m.appendLog(i18n.T("status.failed", msg.Err))
			logUI("[%s] FAILED: %v", msg.StepID, msg.Err)
		}
		if m.logFollow {
			m.logOffset = max(0, m.logTotal()-m.logVisible())
		}
		m.viewport.SetContent(m.logText())
		m.viewport.GotoBottom()
		done := m.phase == phaseInstall && (msg.Status == steps.Failed || m.allFinished())
		if done {
			m.phase = phaseDone
			for _, step := range m.catalog {
				if step.ID == steps.PHPy && !m.phpyEnabled {
					continue
				}
				if m.status[step.ID] == steps.Pending {
					m.status[step.ID] = steps.Skipped
				}
			}
			if m.cancel != nil {
				m.cancel()
			}
			m.events = nil
			m.sudoPrompt = false
			m.editing = false
			m.logStore.Close()
			return m, tea.DisableMouse
		}
		if m.events != nil {
			return m, m.nextEvent
		}
		return m, nil

	case tea.MouseMsg:
		if m.phase == phaseConfirm {
			if m.confirmClean == "sources" || m.confirmClean == "sources-apply" {
				if msg.Button == tea.MouseButtonWheelUp {
					m.scrollConfirm(-1)
				} else if msg.Button == tea.MouseButtonWheelDown {
					m.scrollConfirm(1)
				} else if msg.Button == tea.MouseButtonLeft && msg.X >= extContentX+2 {
					if msg.Y == m.confirmButtonY() {
						if m.confirmClean == "sources-apply" {
							m.executeCleanup()
						} else if len(m.cleanSelected) > 0 {
							m.confirmClean = "sources-apply"
						}
					} else if m.confirmClean == "sources" && msg.Y >= 5+topHeight {
						idx := msg.Y - 5 - topHeight + m.confirmOffset
						if idx >= 0 && idx < len(m.cleanItems) {
							m.cleanCursor = idx
							name := m.cleanItems[idx]
							m.cleanSelected[name] = !m.cleanSelected[name]
						}
					}
				}
				return m, nil
			}
			if msg.Button == tea.MouseButtonWheelUp {
				m.confirmMessage = ""
				m.scrollConfirm(-1)
			} else if msg.Button == tea.MouseButtonWheelDown {
				m.confirmMessage = ""
				m.scrollConfirm(1)
			} else if msg.Button == tea.MouseButtonLeft && msg.Y == m.confirmButtonY() && msg.X >= extContentX+2 {
				m.confirmMessage = ""
				if m.confirmClean == "php" {
					logUI("cleanup confirmed by click: php build")
					m.executeCleanup()
					return m, nil
				}
				contentW := max(10, max(30, m.width-32-4)-4)
				step := max(4, (contentW-2*(confirmButtonCount-1))/confirmButtonCount) + 2
				idx := (msg.X - (extContentX + 2)) / step
				if idx < 0 {
					idx = 0
				}
				if idx >= confirmButtonCount {
					idx = confirmButtonCount - 1
				}
				m.confirmButton = idx
				return m, m.confirmAction(idx)
			}
			return m, nil
		}
		if m.phase == phaseInstall || m.phase == phaseDone {
			if msg.Button == tea.MouseButtonWheelUp {
				m.scrollLog(-1)
			} else if msg.Button == tea.MouseButtonWheelDown {
				m.scrollLog(1)
			}
			return m, nil
		}
		return m, m.handleMouse(msg)

	case spinner.TickMsg:
		var cmd tea.Cmd
		m.spinner, cmd = m.spinner.Update(msg)
		return m, cmd

	case tea.KeyMsg:
		// 安装/完成阶段没有文本输入，优先保证 q 与 Ctrl+C 始终可退出。
		if m.phase == phaseInstall || m.phase == phaseDone {
			if msg.String() == "q" || msg.Type == tea.KeyCtrlC {
				logUI("quit requested (phase=%v)", m.phase)
				m.quitting = true
				if m.cancel != nil {
					m.cancel()
				}
				m.logStore.Close()
				return m, tea.Quit
			}
		}
		if m.phase == phaseConfirm {
			switch m.confirmClean {
			case "php":
				switch msg.String() {
				case "enter":
					logUI("cleanup confirmed: php build")
					m.executeCleanup()
					return m, nil
				case "esc":
					logUI("cleanup cancelled")
					m.confirmClean = ""
					return m, nil
				}
				return m, nil
			case "sources":
				switch msg.String() {
				case "esc":
					logUI("sources cleanup cancelled")
					m.confirmClean = ""
					return m, nil
				case "j", "down":
					m.cleanCursor = min(len(m.cleanItems)-1, m.cleanCursor+1)
					m.ensureCleanVisible()
					return m, nil
				case "k", "up":
					m.cleanCursor = max(0, m.cleanCursor-1)
					m.ensureCleanVisible()
					return m, nil
				case " ":
					if len(m.cleanItems) > 0 {
						name := m.cleanItems[m.cleanCursor]
						m.cleanSelected[name] = !m.cleanSelected[name]
					}
					return m, nil
				case "a":
					all := len(m.cleanSelected) < len(m.cleanItems)
					m.cleanSelected = make(map[string]bool)
					if all {
						for _, name := range m.cleanItems {
							m.cleanSelected[name] = true
						}
					}
					return m, nil
				case "enter":
					if len(m.cleanSelected) > 0 {
						m.confirmClean = "sources-apply"
						logUI("sources cleanup selection: %v", m.selectedCleanItems())
					}
					return m, nil
				}
				return m, nil
			case "sources-apply":
				switch msg.String() {
				case "enter":
					logUI("sources cleanup confirmed")
					m.executeCleanup()
					return m, nil
				case "esc":
					m.confirmClean = "sources"
					return m, nil
				}
				return m, nil
			}
			switch msg.String() {
			case "enter":
				return m, m.confirmAction(m.confirmButton)
			case "esc":
				logUI("confirm cancelled")
				m.phase = phaseSelect
				return m, nil
			case "left", "h":
				m.confirmMessage = ""
				m.confirmButton = (m.confirmButton + confirmButtonCount - 1) % confirmButtonCount
				return m, nil
			case "right", "l":
				m.confirmMessage = ""
				m.confirmButton = (m.confirmButton + 1) % confirmButtonCount
				return m, nil
			case "1", "2", "3":
				m.confirmMessage = ""
				m.confirmButton = int(msg.Runes[0] - '1')
				return m, m.confirmAction(m.confirmButton)
			case "j", "down":
				m.confirmMessage = ""
				m.scrollConfirm(1)
				return m, nil
			case "k", "up":
				m.confirmMessage = ""
				m.scrollConfirm(-1)
				return m, nil
			case "G", "end":
				m.confirmMessage = ""
				m.confirmOffset = max(0, len(m.confirmRows())-m.confirmVisible())
				return m, nil
			}
		}
		if m.phase == phaseInstall || m.phase == phaseDone {
			if msg.String() == "G" || msg.Type == tea.KeyEnd {
				m.jumpToLatestLog()
				return m, nil
			}
		}
		if m.sudoPrompt {
			return m.updateSudoInput(msg)
		}
		if m.editing {
			return m.updateFieldInput(msg)
		}
		switch msg.String() {
		case "ctrl+c", "q":
			logUI("quit requested (phase=%v)", m.phase)
			m.quitting = true
			if m.cancel != nil {
				m.cancel()
			}
			m.logStore.Close()
			return m, tea.Quit
		case "tab":
			if m.phase == phaseSelect {
				if m.focus == focusSidebar {
					m.focus = focusMain
				} else {
					m.focus = focusSidebar
				}
			}
		case "right":
			if m.phase == phaseSelect {
				if m.focus == focusSidebar {
					m.focus = focusMain
				} else if len(m.catalog) > 0 && m.currentComponent() == steps.PHPExt {
					m.moveColumn(1)
				}
			}
		case "left":
			if m.phase == phaseSelect {
				if m.focus == focusMain && len(m.catalog) > 0 && m.currentComponent() == steps.PHPExt {
					m.moveColumn(-1)
				} else {
					m.focus = focusSidebar
				}
			}
		case "j", "down":
			m.move(1)
		case "k", "up":
			m.move(-1)
		case " ":
			if m.phase == phaseSelect {
				if m.focus == focusSidebar {
					it := m.currentItem()
					if it.isAction {
						return m, m.runAction(it.actID)
					}
					if it.isOption {
						m.startEdit(it.optID)
					}
				} else {
					m.mainToggle(m.mainCursor)
					m.save()
				}
			}
		case "a":
			if m.phase == phaseSelect && m.focus == focusSidebar {
				for _, s := range m.catalog {
					m.selected[s.ID] = true
				}
				m.cfg.PHPySelected = true
				m.save()
			}
		case "c":
			if m.phase == phaseSelect && m.focus == focusSidebar {
				for _, s := range m.catalog {
					m.selected[s.ID] = false
				}
			}
		case "l":
			if m.phase == phaseSelect {
				i18n.Toggle()
				m.catalog = steps.Catalog()
			}
		case "enter":
			if m.phase == phaseSelect {
				it := m.currentItem()
				if it.isAction {
					return m, m.runAction(it.actID)
				}
				if it.isOption {
					m.startEdit(it.optID)
				} else if m.focus == focusMain {
					m.mainToggle(m.mainCursor)
				}
			}
		}
	}
	return m, nil
}

// moveColumn 在扩展多列之间左右移动（±1），不按列数跳转。
func (m *Model) moveColumn(delta int) {
	if m.phase != phaseSelect || m.focus != focusMain {
		return
	}
	next := m.mainCursor + delta
	if next >= 0 && next < len(m.mainRows()) {
		m.mainCursor = next
	}
}

func (m Model) logVisible() int {
	return max(1, m.height-topHeight-5)
}

func (m Model) logLineWidth() int {
	return max(10, max(30, m.width-32-4)-4)
}

// appendLog 追加日志；内存只保留最近 memLogLimit 行，旧日志批量写入磁盘。
func (m *Model) appendLog(line string) {
	m.logs = append(m.logs, stripANSI(line))
	if len(m.logs) <= memLogLimit {
		return
	}
	batch := min(logFlushBatch, len(m.logs)-memLogLimit)
	if m.logStore != nil {
		if _, err := m.logStore.AppendBatch(m.logs[:batch]); err != nil {
			logUI("persist install log failed: %v", err)
		}
	}
	m.logs = append([]string(nil), m.logs[batch:]...)
}

func (m Model) logTotal() int {
	return m.logStore.DiskLines() + len(m.logs)
}

// logLines 从全局行号 start 起读取 count 行，按需从磁盘与内存拼接。
func (m Model) logLines(start, count int) []string {
	total := m.logTotal()
	if start >= total || count <= 0 {
		return nil
	}
	end := min(total, start+count)
	disk := m.logStore.DiskLines()
	var out []string
	if start < disk {
		out = append(out, m.logStore.Read(start, min(end, disk)-start)...)
	}
	if end > disk {
		memStart := max(0, start-disk)
		out = append(out, m.logs[memStart:end-disk]...)
	}
	return out
}

// visibleWrappedLogs 只对当前可见窗口折行，保证翻页开销与日志总量无关。
func (m Model) visibleWrappedLogs(width, maxLines int) []string {
	start := m.logOffset
	if start >= m.logTotal() {
		start = max(0, m.logTotal()-1)
	}
	lines := m.logLines(start, m.logVisible())
	var out []string
	for _, line := range lines {
		out = append(out, wrapLogLine(line, width)...)
		if len(out) >= maxLines {
			break
		}
	}
	if len(out) > maxLines {
		out = out[:maxLines]
	}
	return out
}

// wrappedLogs 全量折行（供测试与小量日志使用）。
func (m Model) wrappedLogs() []string {
	width := m.logLineWidth()
	var out []string
	for _, line := range m.logLines(0, m.logTotal()) {
		out = append(out, wrapLogLine(line, width)...)
	}
	return out
}

var ansiPattern = regexp.MustCompile(`\x1b\[[0-9;]*[A-Za-z]`)

func stripANSI(s string) string {
	return ansiPattern.ReplaceAllString(s, "")
}

func wrapLogLine(s string, width int) []string {
	if width <= 0 {
		return []string{s}
	}
	var out []string
	var cur []rune
	col := 0
	for _, r := range s {
		rw := lipgloss.Width(string(r))
		if rw == 0 {
			rw = 1
		}
		if col+rw > width && len(cur) > 0 {
			out = append(out, string(cur))
			cur = nil
			col = 0
		}
		cur = append(cur, r)
		col += rw
	}
	if len(cur) > 0 {
		out = append(out, string(cur))
	}
	if len(out) == 0 {
		out = []string{""}
	}
	return out
}

func (m *Model) scrollLog(delta int) {
	maxOff := max(0, m.logTotal()-m.logVisible())
	next := m.logOffset + delta
	if next < 0 {
		next = 0
	}
	if next > maxOff {
		next = maxOff
	}
	m.logOffset = next
	m.logFollow = next >= maxOff
}

func (m *Model) jumpToLatestLog() {
	logUI("jump to latest log")
	m.logOffset = max(0, m.logTotal()-m.logVisible())
	m.logFollow = true
}

func (m Model) confirmVisible() int {
	// 标题 + 内容 + 空行间隔 + 底部按钮，共 bodyTotal-2 行。
	bodyTotal := max(6, m.height-topHeight-1)
	return max(1, bodyTotal-5)
}

func (m Model) confirmButtonY() int {
	bodyTotal := max(6, m.height-topHeight-1)
	return bodyTotal + 1
}

func (m *Model) scrollConfirm(delta int) {
	maxOff := max(0, len(m.confirmRows())-m.confirmVisible())
	next := m.confirmOffset + delta
	if next < 0 {
		next = 0
	}
	if next > maxOff {
		next = maxOff
	}
	m.confirmOffset = next
}

func (m Model) selectedCleanItems() []string {
	var out []string
	for _, name := range m.cleanItems {
		if m.cleanSelected[name] {
			out = append(out, name)
		}
	}
	return out
}

func (m *Model) ensureCleanVisible() {
	visible := m.confirmVisible()
	if m.cleanCursor < m.confirmOffset {
		m.confirmOffset = m.cleanCursor
	}
	if m.cleanCursor >= m.confirmOffset+visible {
		m.confirmOffset = m.cleanCursor - visible + 1
	}
}

func (m *Model) move(delta int) {
	if m.phase == phaseInstall || m.phase == phaseDone {
		m.scrollLog(delta)
		return
	}
	if m.phase != phaseSelect {
		return
	}
	if m.focus == focusSidebar {
		next := m.cursor + delta
		if next >= 0 && next < len(m.leftItems()) {
			m.cursor = next
			m.mainCursor = 0
			m.mainOffset = 0
		}
	} else {
		step := 1
		if len(m.catalog) > 0 && m.currentComponent() == steps.PHPExt {
			step, _ = m.extLayout()
		}
		next := m.mainCursor + delta*step
		rows := m.mainRows()
		if next >= 0 && next < len(rows) {
			m.mainCursor = next
			visible := max(3, m.height-m.logHeight()-topHeight-8)
			if m.mainCursor < m.mainOffset {
				m.mainOffset = m.mainCursor
			} else if m.mainCursor >= m.mainOffset+visible {
				m.mainOffset = m.mainCursor - visible + 1
			}
		}
	}
}

func (m Model) mainRows() []mainRow {
	it := m.currentItem()
	if it.isAction {
		return []mainRow{{label: m.actionHint(it.actID), kind: rowInfo}}
	}
	if it.isOption {
		rows := []mainRow{{label: m.optionLabel(it.optID), value: m.optionValue(it.optID), kind: rowOption}}
		if it.optID == optProxy {
			rows = append(rows, mainRow{label: i18n.T("opt.pkg_proxy"), value: onOff(m.cfg.PkgProxy), kind: rowPkgProxy})
		}
		return rows
	}
	id := it.compID
	switch id {
	case steps.LibPHP:
		rows := []mainRow{
			{label: i18n.T("panel.php_ver_label"), value: m.cfg.PHPVersion, kind: rowRadio},
			{label: i18n.T("panel.zts_label"), value: onOff(m.cfg.ZTS), kind: rowZTSCheck, locked: m.ztsLocked()},
		}
		if m.cfg.SwooleEnabled {
			for _, opt := range config.SwooleOptionsForOS(m.info.OS) {
				label := opt.LabelZH
				if i18n.Current() == i18n.EN {
					label = opt.LabelEN
				}
				rows = append(rows, mainRow{label: label, value: onOff(m.swooleOn[opt.Flag]), kind: rowToggle, flag: opt.Flag})
			}
		}
		return rows
	case steps.PHPExt:
		rows := make([]mainRow, 0, len(m.dynamicExtensions()))
		for _, d := range m.dynamicExtensions() {
			rows = append(rows, mainRow{label: d.Name, value: onOff(m.extOn[d.Name]), kind: rowToggle, flag: d.Name})
		}
		return rows
	case steps.SystemDeps, steps.Compiler:
		key := string(id)
		plan, ok := m.plans[key]
		if !ok {
			plan = steps.PackagePlanWithInstalled(m.cfg, m.info, key, m.installed)
			m.plans[key] = plan
		}
		rows := make([]mainRow, 0, len(plan))
		for _, p := range plan {
			reason := p.Reason
			if p.Installed {
				reason += "（" + i18n.T("pkg.installed") + "）"
			}
			rows = append(rows, mainRow{label: p.Name, value: "[x]", kind: rowLocked, reason: reason})
		}
		return rows
	case steps.PHPy:
		return []mainRow{
			{label: i18n.T("opt.phpy_enable"), value: onOff(m.phpyEnabled), kind: rowPhpyCheck},
			{label: m.pythonRuntimeLine(), kind: rowInfo},
			{label: m.pythonHeadersLine(), kind: rowInfo},
			{label: m.pythonLibLine(), kind: rowInfo},
		}
	default:
		return []mainRow{{label: i18n.T("panel.no_config"), kind: rowInfo}}
	}
}

func (m Model) ztsLocked() bool {
	return m.swooleOn["--enable-swoole-thread"]
}

func onOff(v bool) string {
	if v {
		return "ON"
	}
	return "OFF"
}

// syncConfigFromSelection 将界面勾选同步到配置并失效包计划缓存，保证系统依赖库列表实时联动。
func (m *Model) syncConfigFromSelection() {
	m.cfg.SwooleOptions = nil
	for _, opt := range config.SwooleOptionsForOS(m.info.OS) {
		if m.swooleOn[opt.Flag] {
			m.cfg.SwooleOptions = append(m.cfg.SwooleOptions, opt.Flag)
		}
	}
	m.cfg.DynamicExtensions = nil
	for _, d := range m.dynamicExtensions() {
		if m.extOn[d.Name] {
			m.cfg.DynamicExtensions = append(m.cfg.DynamicExtensions, d.Name)
		}
	}
	m.cfg.PHPySelected = m.phpyEnabled
	m.plans = make(map[string][]steps.PackageStatus)
}

func (m *Model) mainToggle(idx int) {
	rows := m.mainRows()
	if idx < 0 || idx >= len(rows) {
		return
	}
	row := rows[idx]
	switch row.kind {
	case rowPhpyCheck:
		m.phpyEnabled = !m.phpyEnabled
		m.syncConfigFromSelection()
		m.save()
	case rowOption:
		it := m.currentItem()
		if it.isOption {
			m.startEdit(it.optID)
		}
	case rowRadio:
		m.phpVerIdx = (m.phpVerIdx + 1) % len(config.PHPVersions)
		m.cfg.PHPVersion = config.PHPVersions[m.phpVerIdx]
		m.syncConfigFromSelection()
	case rowZTSCheck:
		if !row.locked {
			m.cfg.ZTS = !m.cfg.ZTS
			if m.cfg.ZTS {
				m.swooleOn["--enable-swoole-thread"] = true
			}
			m.syncConfigFromSelection()
			m.save()
		}
	case rowPkgProxy:
		m.cfg.PkgProxy = !m.cfg.PkgProxy
		m.save()
	case rowToggle:
		if m.currentComponent() == steps.LibPHP {
			on := !m.swooleOn[row.flag]
			m.swooleOn[row.flag] = on
			if row.flag == "--enable-swoole-thread" && on {
				m.cfg.ZTS = true
			}
		} else {
			m.extOn[row.flag] = !m.extOn[row.flag]
		}
		m.syncConfigFromSelection()
		m.save()
	}
	logUI("toggle: %s %s", row.label, row.flag)
}

// leftRowY 返回 left 中第 i 项的绝对屏幕 y 坐标。
// 分组顺序：配置选项（3 项）→ 组件清单 → 执行操作。
func leftRowY(i, catalogLen int) int {
	if i < sidebarOptionCount {
		return 5 + i
	}
	if i < sidebarOptionCount+catalogLen {
		return 10 + (i - sidebarOptionCount)
	}
	return 12 + catalogLen + (i - sidebarOptionCount - catalogLen)
}

func (m *Model) handleMouse(msg tea.MouseMsg) tea.Cmd {
	switch msg.Button {
	case tea.MouseButtonWheelUp:
		m.move(-1)
	case tea.MouseButtonWheelDown:
		m.move(1)
	case tea.MouseButtonLeft:
		if msg.Y < 1+topHeight || m.phase != phaseSelect {
			return nil
		}
		idx := msg.Y - 3 - topHeight - 2
		if msg.X < 34 {
			m.focus = focusSidebar
			items := m.leftItems()
			for i := range items {
				if msg.Y == leftRowY(i, len(m.catalog)) {
					m.cursor = i
					m.mainCursor = 0
					if items[i].isAction {
						return m.runAction(items[i].actID)
					}
					break
				}
			}
			return nil
		}
		m.focus = focusMain
		if len(m.catalog) > 0 && m.currentComponent() == steps.PHPExt {
			startY := m.extDynamicAbsY()
			if msg.Y < startY {
				return nil
			}
			cols, colWidth := m.extLayout()
			row := msg.Y - startY
			col := (msg.X - extContentX) / colWidth
			target := row*cols + col
			if col >= 0 && col < cols && target >= 0 && target < len(m.dynamicExtensions()) {
				m.mainCursor = target
				m.mainToggle(target)
			}
			return nil
		}
		rows := m.mainRows()
		if idx >= 0 && idx < len(rows) {
			m.mainCursor = idx
			visible := max(3, m.height-m.logHeight()-topHeight-8)
			if idx >= m.mainOffset+visible || idx < m.mainOffset {
				m.mainOffset = max(0, idx-visible/2)
			}
			m.mainToggle(idx)
		}
	}
	return nil
}

func (m *Model) runAction(id actionID) tea.Cmd {
	switch id {
	case actQuit:
		logUI("quit action")
		m.quitting = true
		return tea.Quit
	case actInstall:
		m.cfg.PHPVersion = config.PHPVersions[m.phpVerIdx]
		m.syncConfigFromSelection()
		m.save() // 点击「开始安装」即保存当前全部选项（含 sudo 密码提示前）
		m.phase = phaseConfirm
		m.confirmOffset = 0
		m.confirmButton = 0
		m.confirmClean = ""
		m.confirmMessage = ""
		logUI("start-install action: php=%s zts=%v swoole=%v options=%v ext=%v",
			m.cfg.PHPVersion, m.cfg.ZTS, m.cfg.SwooleEnabled, m.cfg.SwooleOptions, m.cfg.DynamicExtensions)
		return nil
	}
	return nil
}

// confirmStart 在确认页按确定后进入安装（或先提示 sudo 密码）。
func (m *Model) confirmStart() tea.Cmd {
	if m.cfg.NoSudo || !m.info.UseSudo || !m.info.HasTool("sudo") {
		logUI("sudo not required")
		return tea.Batch(tea.DisableMouse, m.startInstall())
	}
	if err := exec.Command("sudo", "-n", "true").Run(); err == nil {
		logUI("sudo available without password")
		return tea.Batch(tea.DisableMouse, m.startInstall())
	}
	logUI("sudo password required")
	m.sudoRequired = true
	m.sudoPrompt = true
	m.sudoPass = ""
	m.phase = phaseSudo
	return tea.DisableMouse
}

// confirmAction 执行确认页按钮动作：0 开始安装，1 清理 PHP 编译，2 清理源码包。
func (m *Model) confirmAction(idx int) tea.Cmd {
	switch idx {
	case 0:
		logUI("confirm button pressed")
		return m.confirmStart()
	case 1:
		m.confirmClean = "php"
		logUI("requested cleanup: php build")
		return nil
	case 2:
		m.confirmClean = "sources"
		m.cleanItems = append([]string(nil), steps.SourcePackages...)
		m.cleanCursor = 0
		m.cleanSelected = map[string]bool{m.cleanItems[0]: true}
		m.confirmOffset = 0
		logUI("requested cleanup: sources (targets=%v)", m.cleanItems)
		return nil
	}
	return nil
}

// executeCleanup 删除用户确认的 PHP 编译目录或选中的源码包。
func (m *Model) executeCleanup() {
	switch m.confirmClean {
	case "php":
		dir, err := steps.CleanPHPBuild(m.cfg)
		if err != nil {
			m.confirmMessage = i18n.T("confirm.clean_fail", err)
			logUI("clean php failed: %v", err)
		} else {
			m.confirmMessage = i18n.T("confirm.clean_done_php", dir)
			logUI("clean php done: %s", dir)
		}
	case "sources", "sources-apply":
		var selected []string
		for _, name := range m.cleanItems {
			if m.cleanSelected[name] {
				selected = append(selected, name)
			}
		}
		removed, err := steps.CleanSourcesNamed(m.cfg, selected)
		if err != nil {
			m.confirmMessage = i18n.T("confirm.clean_fail", err)
			logUI("clean sources failed: %v", err)
		} else {
			m.confirmMessage = i18n.T("confirm.clean_done_src", strings.Join(removed, ", "))
			logUI("clean sources done: %v", removed)
		}
		m.cleanSelected = make(map[string]bool)
	}
	m.confirmClean = ""
	m.plans = make(map[string][]steps.PackageStatus)
}

func (m *Model) updateSudoInput(msg tea.KeyMsg) (tea.Model, tea.Cmd) {
	switch msg.Type {
	case tea.KeyCtrlC:
		m.quitting = true
		return m, tea.Quit
	case tea.KeyEsc:
		logUI("sudo prompt cancelled")
		m.sudoPrompt = false
		m.sudoPass = ""
		m.phase = phaseConfirm
	case tea.KeyEnter:
		logUI("sudo password submitted")
		m.sudoPrompt = false
		return m, m.startInstall()
	case tea.KeyBackspace:
		runes := []rune(m.sudoPass)
		if len(runes) > 0 {
			m.sudoPass = string(runes[:len(runes)-1])
		}
	default:
		if len(msg.Runes) > 0 {
			m.sudoPass += string(msg.Runes)
		}
	}
	return m, nil
}

func (m *Model) startEdit(id optionID) {
	m.editing = true
	m.fieldInput = "" // 进入编辑直接输入即替换；原值在右侧提示中保留
}

func (m Model) updateFieldInput(msg tea.KeyMsg) (tea.Model, tea.Cmd) {
	it := m.currentItem()
	switch msg.Type {
	case tea.KeyCtrlC:
		m.quitting = true
		return m, tea.Quit
	case tea.KeyEsc:
		m.editing = false
	case tea.KeyEnter:
		val := strings.TrimSpace(m.fieldInput)
		switch it.optID {
		case optPath:
			if val != "" {
				m.cfg.InstallDir = val
				m.plans = make(map[string][]steps.PackageStatus)
			}
		case optProxy:
			m.cfg.Proxy = val
		case optJobs:
			if n, err := strconv.Atoi(val); err == nil && n > 0 {
				m.cfg.Jobs = n
			}
		}
		m.editing = false
		m.save()
		if it.optID == optProxy {
			logUI("option saved: proxy_set=%v", val != "")
		} else {
			logUI("option saved: %s=%s", it.optID, val)
		}
	case tea.KeyBackspace:
		runes := []rune(m.fieldInput)
		if len(runes) > 0 {
			m.fieldInput = string(runes[:len(runes)-1])
		}
	case tea.KeyCtrlU:
		m.fieldInput = ""
	default:
		if len(msg.Runes) > 0 {
			m.fieldInput += string(msg.Runes)
		}
	}
	return m, nil
}

// confirmRows 生成安装前确认汇总内容，并按主面板宽度折行。
func (m Model) confirmRows() []string {
	width := m.logLineWidth()
	var rows []string
	add := func(s string) {
		rows = append(rows, wrapLogLine(stripANSI(s), width)...)
	}
	add(headerStyle.Render(i18n.T("confirm.config")))
	add(fmt.Sprintf("  %s: %s", i18n.T("opt.install_path"), m.cfg.InstallDir))
	add(fmt.Sprintf("  PHP: %s   ZTS: %s   --job: %d", m.cfg.PHPVersion, onOff(m.cfg.ZTS), m.cfg.Jobs))
	add(fmt.Sprintf("  %s: %s", i18n.T("opt.proxy"), m.proxyStatus()))
	rows = append(rows, "")

	pm := m.info.PkgManager
	sysPlan := steps.PackagePlanWithInstalled(m.cfg, m.info, string(steps.SystemDeps), m.installed)
	compPlan := steps.PackagePlanWithInstalled(m.cfg, m.info, string(steps.Compiler), m.installed)
	var pending []string
	for _, p := range append(sysPlan, compPlan...) {
		if !p.Installed {
			pending = append(pending, p.Name)
		}
	}
	add(headerStyle.Render(i18n.T("confirm.packages", pm)))
	if len(pending) == 0 {
		add("  " + i18n.T("confirm.all_ready"))
	} else {
		for i := 0; i < len(pending); i += 8 {
			add("  " + strings.Join(pending[i:min(len(pending), i+8)], " "))
		}
	}
	rows = append(rows, "")

	add(headerStyle.Render(i18n.T("confirm.static")))
	add("  " + strings.Join(config.StaticExtensionNamesForConfig(m.cfg), ", "))
	add(headerStyle.Render(i18n.T("confirm.dynamic")))
	dyn := m.cfg.DynamicExtensions
	if len(dyn) == 0 {
		dyn = []string{i18n.T("opt.proxy_none")}
	}
	add("  " + strings.Join(dyn, ", "))
	if m.phpyEnabled {
		add("  phpy: ON")
	}
	rows = append(rows, "")

	add(headerStyle.Render(i18n.T("confirm.swoole")))
	if m.cfg.SwooleEnabled {
		opts := m.cfg.SwooleOptions
		if len(opts) == 0 {
			opts = []string{i18n.T("opt.proxy_none")}
		}
		add("  swoole: ON  " + strings.Join(opts, " "))
	} else {
		add("  swoole: OFF")
	}
	rows = append(rows, "")

	add(headerStyle.Render(i18n.T("confirm.configure")))
	add("  " + strings.Join(config.ConfigureArgs(m.cfg, m.info.OS), " "))
	return rows
}

func (m Model) phaseDuration(id steps.ID) time.Duration {
	if d, ok := m.phaseElapsed[id]; ok {
		return d
	}
	if start := m.phaseStart[id]; !start.IsZero() {
		return time.Since(start)
	}
	return 0
}

func formatDuration(d time.Duration) string {
	if d < time.Second {
		return fmt.Sprintf("%dms", d.Milliseconds())
	}
	if d < time.Minute {
		return fmt.Sprintf("%ds", int(d.Seconds()))
	}
	return fmt.Sprintf("%dm%02ds", int(d.Minutes()), int(d.Seconds())%60)
}

func (m Model) logText() string {
	if len(m.logs) == 0 {
		return mutedStyle.Render(i18n.T("status.waiting"))
	}
	return strings.Join(m.logs, "\n")
}

func (m Model) logHeight() int {
	return 6
}

func (m Model) allFinished() bool {
	for _, s := range m.catalog {
		if s.ID == steps.PHPy && !m.phpyEnabled {
			continue
		}
		st := m.status[s.ID]
		if st != steps.Done && st != steps.Failed && st != steps.Skipped {
			return false
		}
	}
	return true
}

func (m *Model) startInstall() tea.Cmd {
	m.editing = false
	m.selected[steps.PHPy] = m.phpyEnabled // 唯一可勾选项
	m.cfg.PHPySelected = m.phpyEnabled
	m.phase = phaseInstall
	m.cfg.PHPySelected = m.selected[steps.PHPy]
	m.cfg.PHPVersion = config.PHPVersions[m.phpVerIdx]
	m.syncConfigFromSelection()
	m.save()
	_ = os.MkdirAll(m.cfg.InstallDir, 0o755)
	m.logStore.Close()
	if store, err := logstore.New(filepath.Join(m.cfg.InstallDir, "install.log")); err == nil {
		m.logStore = store
	} else {
		logUI("open install log failed: %v", err)
		m.logStore = nil
	}
	m.logs = nil
	m.logOffset = 0
	m.logFollow = true
	m.installStart = time.Now()
	m.phaseStart = make(map[steps.ID]time.Time)
	m.phaseElapsed = make(map[steps.ID]time.Duration)
	m.viewport.SetContent("")
	logUI("install started: configure=%s", strings.Join(config.ConfigureArgs(m.cfg, m.info.OS), " "))
	ctx, cancel := context.WithCancel(context.Background())
	m.cancel = cancel
	events := make(chan steps.Event, 128)
	m.events = events
	runner := steps.NewRunner(m.cfg, m.info, func(ev steps.Event) {
		select {
		case events <- ev:
		case <-ctx.Done():
		}
	})
	if m.sudoRequired {
		runner.SudoPassword = m.sudoPass // 仅通过 stdin 传给 sudo -S，不写日志或配置
	}
	m.sudoPrompt = false
	m.sudoPass = ""
	chosen := make([]steps.Step, 0, len(m.catalog))
	for _, s := range m.catalog {
		if s.ID == steps.PHPy && !m.phpyEnabled {
			continue
		}
		chosen = append(chosen, s)
	}
	go func() {
		defer close(events)
		for _, s := range chosen {
			if ctx.Err() != nil {
				return
			}
			if err := steps.Install(ctx, runner, s.ID); err != nil {
				cancel() // 任一组件失败（含源码下载失败）立即停止后续安装
				return
			}
		}
	}()
	return func() tea.Msg {
		ev, ok := <-events
		if !ok {
			return nil
		}
		return ev
	}
}

func (m Model) nextEvent() tea.Msg {
	if m.events == nil {
		return nil
	}
	ev, ok := <-m.events
	if !ok {
		return nil
	}
	return ev
}

// View 实现 tea.Model。
func (m Model) View() string {
	if m.quitting {
		return ""
	}
	leftW := 32
	rightW := max(30, m.width-leftW-4)
	bodyTotal := max(6, m.height-topHeight-1)
	leftH := bodyTotal - 2
	top := topStyle.Width(m.width - 2).Render(
		truncateToWidth(i18n.T("app.title")+" "+config.Version+
			fmt.Sprintf("  ·  %s/%s · %s · %s · --job %d · %s",
				m.info.OS, m.info.Arch, m.info.PkgManager, m.cfg.InstallDir, m.cfg.Jobs, m.proxyStatus()), m.width-4))
	left := m.renderSidebar(leftW, leftH)
	var right string
	if m.phase == phaseConfirm {
		right = m.renderConfirm(rightW, bodyTotal-2)
	} else {
		right = m.renderMain(rightW, bodyTotal-2, max(1, bodyTotal-4))
	}
	body := lipgloss.JoinHorizontal(lipgloss.Top, left, right)
	return top + "\n" + body + "\n" + truncateToWidth(m.renderFooter(), m.width)
}

// truncateToWidth 按终端列宽截断（中文按 2 列计算），避免自动换行破坏布局。
func truncateToWidth(s string, maxW int) string {
	if maxW <= 0 {
		return ""
	}
	var out []rune
	w := 0
	for _, r := range s {
		rw := lipgloss.Width(string(r))
		if rw == 0 {
			rw = 1
		}
		if w+rw > maxW {
			break
		}
		out = append(out, r)
		w += rw
	}
	return string(out)
}

func statusGlyph(st steps.Status) string {
	switch st {
	case steps.Done:
		return okStyle.Render("✔")
	case steps.Failed:
		return errStyle.Render("✘")
	case steps.Running:
		return "⋯"
	default:
		return mutedStyle.Render("·")
	}
}

func (m Model) renderSidebar(w, h int) string {
	var b strings.Builder
	active := func(idx int) bool { return m.focus == focusSidebar && idx == m.cursor && m.phase == phaseSelect }
	writeRow := func(idx int, plain, colored string) {
		if active(idx) {
			b.WriteString(selectedBarStyle.Width(w - 4).Render("▸ " + plain) + "\n")
		} else {
			b.WriteString(rowStyle.Render("  " + colored) + "\n")
		}
	}
	opts := []optionID{optPath, optProxy, optJobs}
	b.WriteString(headerStyle.Render(i18n.T("panel.options")) + "\n")
	for j, opt := range opts {
		writeRow(j, "· "+m.optionLabel(opt), mutedStyle.Render("·")+" "+m.optionLabel(opt))
	}
	b.WriteString("\n")
	b.WriteString(headerStyle.Render(i18n.T("panel.list")) + "\n")
	for i, s := range m.catalog {
		glyph := "·"
		switch m.status[s.ID] {
		case steps.Done:
			glyph = "✔"
		case steps.Failed:
			glyph = "✘"
		case steps.Running:
			glyph = "⋯"
		}
		plain := fmt.Sprintf("%s %s", glyph, s.Title)
		colored := fmt.Sprintf("%s %s", statusGlyph(m.status[s.ID]), s.Title)
		if d := m.phaseDuration(s.ID); d > 0 {
			suffix := formatDuration(d)
			plain = fmt.Sprintf("%s %s  %s", glyph, s.Title, suffix)
			colored = fmt.Sprintf("%s %s  %s", statusGlyph(m.status[s.ID]), s.Title, mutedStyle.Render(suffix))
		}
		writeRow(len(opts)+i, plain, colored)
	}
	b.WriteString("\n")
	b.WriteString(headerStyle.Render(i18n.T("panel.actions")) + "\n")
	acts := []actionID{actInstall, actQuit}
	for j, act := range acts {
		idx := len(opts) + len(m.catalog) + j
		writeRow(idx, "· "+m.actionLabel(act), mutedStyle.Render("·")+" "+m.actionLabel(act))
	}
	return panelStyle.Width(w).Height(h).Render(b.String())
}

// renderConfirm 展示安装前汇总信息与底部确定按钮，内容可滚动。
func (m Model) renderConfirm(w, h int) string {
	contentW := max(10, w-4)
	visible := m.confirmVisible()
	lines := make([]string, 0, visible+2)

	if m.confirmClean == "sources" || m.confirmClean == "sources-apply" {
		lines = append(lines, headerStyle.Render(truncateToWidth(i18n.T("confirm.clean_src_sel"), contentW)))
		start := m.confirmOffset
		if start >= len(m.cleanItems) {
			start = max(0, len(m.cleanItems)-1)
		}
		end := min(len(m.cleanItems), start+visible)
		if len(m.cleanItems) == 0 {
			lines = append(lines, rowStyle.Render(i18n.T("confirm.clean_src_empty")))
		}
		for i := start; i < end; i++ {
			name := m.cleanItems[i]
			box := "[ ]"
			if m.cleanSelected[name] {
				box = "[x]"
			}
			prefix := "  "
			if i == m.cleanCursor {
				prefix = "▸ "
			}
			cell := truncateToWidth(prefix+box+" "+name, contentW)
			if i == m.cleanCursor {
				lines = append(lines, selectedBarStyle.Width(contentW).Render(cell+strings.Repeat(" ", max(0, contentW-lipgloss.Width(cell)))))
			} else {
				lines = append(lines, rowStyle.Render(cell))
			}
		}
		lines = append(lines, "")
		if m.confirmClean == "sources-apply" {
			lines = append(lines, errStyle.Render(truncateToWidth(i18n.T("confirm.clean_src_apply", len(m.cleanSelected)), contentW)))
		} else {
			lines = append(lines, mutedStyle.Render(truncateToWidth(i18n.T("confirm.clean_sel_hint"), contentW)))
		}
		return panelStyle.Width(w).Height(h).Render(strings.Join(lines, "\n"))
	}

	rows := m.confirmRows()
	start := m.confirmOffset
	if start >= len(rows) {
		start = max(0, len(rows)-1)
	}
	end := min(len(rows), start+visible)
	lines = append(lines, headerStyle.Render(i18n.T("confirm.title")))
	for _, line := range rows[start:end] {
		lines = append(lines, rowStyle.Render(line))
	}
	lines = append(lines, "") // 安装信息与按钮之间留出间隔
	switch {
	case m.confirmMessage != "":
		lines = append(lines, okStyle.Render(truncateToWidth(m.confirmMessage, contentW)))
	case m.confirmClean == "php":
		msg := i18n.T("confirm.clean_php_q", filepath.Join(m.cfg.InstallDir, "php-"+m.cfg.PHPVersion)) + "  " + i18n.T("confirm.clean_yes")
		lines = append(lines, errStyle.Render(truncateToWidth(msg, contentW)))
	default:
		labels := []string{
			"[1] " + i18n.T("confirm.button"),
			"[2] " + i18n.T("confirm.btn_clean_php"),
			"[3] " + i18n.T("confirm.btn_clean_src"),
		}
		colW := max(4, (contentW-2*(confirmButtonCount-1))/confirmButtonCount)
		var cells []string
		for i, label := range labels {
			cell := truncateToWidth(label, colW-2)
			text := " " + cell + strings.Repeat(" ", max(0, colW-2-lipgloss.Width(cell))) + " "
			if i == m.confirmButton {
				cells = append(cells, selectedBarStyle.Width(colW).Render(text))
			} else {
				cells = append(cells, rowStyle.Width(colW).Render(text))
			}
		}
		lines = append(lines, strings.Join(cells, "  "))
	}
	return panelStyle.Width(w).Height(h).Render(strings.Join(lines, "\n"))
}

func (m Model) renderMain(w, h, visible int) string {
	var b strings.Builder
	render := func() string {
		return panelStyle.Width(w).Height(h).Render(strings.TrimSuffix(b.String(), "\n"))
	}
	if m.sudoPrompt {
		b.WriteString(headerStyle.Render(i18n.T("panel.sudo_title")) + "\n\n")
		b.WriteString(truncateToWidth(i18n.T("panel.sudo_prompt")+strings.Repeat("*", len([]rune(m.sudoPass)))+"_", w-4) + "\n\n")
		b.WriteString(mutedStyle.Render(truncateToWidth(i18n.T("panel.sudo_hint"), w-4)) + "\n")
		return render()
	}
	if m.phase == phaseInstall || m.phase == phaseDone {
		width := max(10, w-4)
		maxLines := max(1, h-2)
		wrapped := m.visibleWrappedLogs(width, maxLines)
		total := m.logTotal()
		start := m.logOffset
		if start >= total {
			start = max(0, total-1)
		}
		end := min(total, start+m.logVisible())
		totalElapsed := ""
		if !m.installStart.IsZero() {
			totalElapsed = " · " + i18n.T("status.total", formatDuration(time.Since(m.installStart)))
		}
		current := ""
		for _, s := range m.catalog {
			if m.status[s.ID] == steps.Running {
				current = " · " + s.Title + " " + formatDuration(m.phaseDuration(s.ID))
				break
			}
		}
		scroll := truncateToWidth(fmt.Sprintf("↑↓/滚轮 滚动 · 第 %d-%d / %d 行%s%s", start+1, max(start+1, end), total, totalElapsed, current), width)
		lines := make([]string, 0, maxLines+2)
		lines = append(lines, headerStyle.Render(i18n.T("panel.install_steps")))
		if m.phase == phaseInstall {
			lines = append(lines, m.spinner.View()+" "+i18n.T("status.installing")+"  "+mutedStyle.Render(scroll))
		} else if m.errCount == 0 {
			lines = append(lines, okStyle.Render(i18n.T("status.all_done"))+"  "+mutedStyle.Render(scroll))
		} else {
			lines = append(lines, errStyle.Render(i18n.T("status.some_failed", m.errCount))+"  "+mutedStyle.Render(scroll))
		}
		for _, line := range wrapped {
			lines = append(lines, rowStyle.Render(line))
		}
		b.WriteString(strings.Join(lines, "\n"))
		return render()
	}
	it := m.currentItem()
	if it.isAction {
		b.WriteString(headerStyle.Render(m.actionLabel(it.actID)) + "\n\n")
		b.WriteString(rowStyle.Render(truncateToWidth(m.actionHint(it.actID), w-4)) + "\n")
		return render()
	}
	if it.isOption {
		b.WriteString(headerStyle.Render(truncateToWidth(m.optionLabel(it.optID), w-4)) + "\n")
		if m.editing {
			b.WriteString(mutedStyle.Render(truncateToWidth(i18n.T("panel.paste_hint"), w-4)) + "\n")
		}
	} else if s := m.currentCatalogStep(); s.ID != "" {
		header := truncateToWidth(s.Title+" · "+s.Description, w-4)
		b.WriteString(headerStyle.Render(header) + "\n")
	}
	if len(m.catalog) > 0 && m.currentComponent() == steps.PHPExt {
		cols, colWidth := m.extLayout()
		b.WriteString(headerStyle.Render(i18n.T("ext.group_static")) + "\n")
		staticNames := config.StaticExtensionNamesForConfig(m.cfg)
		for i := 0; i < len(staticNames); i += cols {
			var cells []string
			for j := 0; j < cols && i+j < len(staticNames); j++ {
				text := truncateToWidth("[x] "+staticNames[i+j], colWidth-1)
				cells = append(cells, okStyle.Render(fmt.Sprintf("%-"+strconv.Itoa(colWidth)+"s", text)))
			}
			b.WriteString(rowStyle.Render(strings.Join(cells, "")) + "\n")
		}
		b.WriteString(headerStyle.Render(i18n.T("ext.group_dynamic")) + "\n")
		for i := 0; i < len(m.dynamicExtensions()); i += cols {
			var cells []string
			for j := 0; j < cols && i+j < len(m.dynamicExtensions()); j++ {
				idx := i + j
				d := m.dynamicExtensions()[idx]
				box := "[ ]"
				if m.extOn[d.Name] {
					box = "[x]"
				}
				plain := fmt.Sprintf("%-"+strconv.Itoa(colWidth)+"s", truncateToWidth(box+" "+d.Name, colWidth-1))
				cell := rowStyle.Render(plain)
				if m.extOn[d.Name] {
					cell = okStyle.Render(plain)
				}
				if m.focus == focusMain && idx == m.mainCursor && m.phase == phaseSelect {
					cell = selectedBarStyle.Width(colWidth).Render(plain)
				}
				cells = append(cells, cell)
			}
			b.WriteString(strings.Join(cells, "") + "\n")
		}
		return render()
	}
	rows := m.mainRows()
	start := m.mainOffset
	if start >= len(rows) {
		start = max(0, len(rows)-1)
	}
	end := min(len(rows), start+visible)
	for i := start; i < end; i++ {
		plain, colored := m.renderRowPair(w, rows[i])
		plain = truncateToWidth(plain, w-6)
		active := m.focus == focusMain && i == m.mainCursor && m.phase == phaseSelect
		if active {
			b.WriteString(selectedBarStyle.Width(w - 4).Render("▸ " + plain) + "\n")
		} else {
			b.WriteString(rowStyle.Render("  " + colored) + "\n")
		}
	}
	return render()
}

// renderRowPair 返回同一行的纯文本与带色版本；选中行用纯文本以保证背景色块覆盖整行文字。
func (m Model) renderRowPair(w int, row mainRow) (plain, colored string) {
	maxW := max(10, w-6)
	var text string
	switch row.kind {
	case rowRadio:
		var opts []string
		for vi, ver := range config.PHPVersions {
			mark := "( )"
			if vi == m.phpVerIdx {
				mark = "(*)"
			}
			opts = append(opts, fmt.Sprintf("%s %s", mark, ver))
		}
		text = fmt.Sprintf("%-30s %s", row.label, strings.Join(opts, "  "))
		plain = truncateToWidth(text, maxW)
		colored = strings.Replace(plain, "(*)", okStyle.Render("(*)"), 1)
	case rowZTSCheck, rowToggle, rowPhpyCheck, rowPkgProxy:
		box := "[ ]"
		if row.value == "ON" || (row.kind == rowPhpyCheck && m.phpyEnabled) {
			box = "[x]"
		}
		label := row.label
		if row.kind == rowZTSCheck && row.locked {
			label = i18n.T("panel.zts_locked")
		}
		text = fmt.Sprintf("%s %s", box, label)
		plain = truncateToWidth(text, maxW)
		colored = plain
		if strings.HasPrefix(plain, "[x]") {
			colored = okStyle.Render("[x]") + plain[3:]
		}
	case rowLocked:
		reason := row.reason
		if reason == "" {
			reason = i18n.T("ext.static_locked")
		}
		text = fmt.Sprintf("%s %-34s %s", "[x]", row.label, reason)
		plain = truncateToWidth(text, maxW)
		colored = okStyle.Render("[x]") + plain[3:]
	case rowOption:
		if m.editing {
			text = fmt.Sprintf("%s: %s_", row.label, m.fieldInput)
		} else {
			text = fmt.Sprintf("%s: %s", row.label, row.value)
		}
		plain = truncateToWidth(text, maxW)
		colored = plain
		if idx := strings.Index(plain, ": "); idx >= 0 {
			colored = plain[:idx+2] + okStyle.Render(plain[idx+2:])
		}
	case rowInstalled, rowPending:
		box := "[ ]"
		if row.kind == rowInstalled {
			box = "[x]"
		}
		text = fmt.Sprintf("%s %-28s %s", box, row.label, row.reason)
		plain = truncateToWidth(text, maxW)
		colored = plain
		if strings.HasPrefix(plain, "[x]") {
			colored = okStyle.Render("[x]") + plain[3:]
		}
	case rowInfo:
		plain = truncateToWidth(row.label, maxW)
		colored = mutedStyle.Render(plain)
	}
	return plain, colored
}

func (m Model) renderFooter() string {
	if m.phase == phaseConfirm {
		return statusStyle.Render(i18n.T("footer.confirm"))
	}
	if m.phase == phaseSudo {
		return statusStyle.Render(i18n.T("panel.sudo_hint"))
	}
	if m.phase == phaseInstall {
		return statusStyle.Render(i18n.T("footer.install"))
	}
	if m.phase == phaseDone {
		return statusStyle.Render(i18n.T("footer.done"))
	}
	return statusStyle.Render(i18n.T("footer.select"))
}

func (m Model) proxyStatus() string {
	if m.cfg.Proxy != "" {
		return i18n.T("panel.proxy_on")
	}
	return i18n.T("panel.proxy_off")
}

func (m Model) pythonRuntimeLine() string {
	p := m.pythonInfo
	if !p.Found {
		return i18n.T("py.not_found")
	}
	return i18n.T("py.runtime", p.Version, p.Executable)
}

func (m Model) pythonHeadersLine() string {
	p := m.pythonInfo
	if !p.Found {
		return i18n.T("py.headers_unknown")
	}
	if p.Headers {
		return i18n.T("py.headers_ok", p.IncludeDir)
	}
	return i18n.T("py.headers_missing")
}

func (m Model) pythonLibLine() string {
	p := m.pythonInfo
	if !p.Found || p.LibName == "" {
		return i18n.T("py.lib_unknown")
	}
	if p.LibFound {
		return i18n.T("py.lib_ok", p.LibName, p.LibPath)
	}
	return i18n.T("py.lib_missing", p.LibName)
}
