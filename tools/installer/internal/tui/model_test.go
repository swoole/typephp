package tui

import (
	"fmt"
	"errors"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	tea "github.com/charmbracelet/bubbletea"
	"github.com/charmbracelet/lipgloss"

	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/i18n"
	"github.com/swoole/typephp/installer/internal/logstore"
	"github.com/swoole/typephp/installer/internal/steps"
	"github.com/swoole/typephp/installer/internal/system"
)

// TestMain 将所有 TUI 测试的配置目录隔离到临时路径，防止覆盖用户真实配置。
func TestMain(m *testing.M) {
	dir, err := os.MkdirTemp("", "tpi-tui-test-*")
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	_ = os.Setenv("XDG_CONFIG_HOME", dir)
	code := m.Run()
	_ = os.RemoveAll(dir)
	os.Exit(code)
}

func newTestModel() Model {
	cfg := config.Load()
	cfg.PHPVersion = "8.5"
	return New(cfg, system.Info{OS: "linux", Arch: "x64", PkgManager: "apt-get"}, config.SavedConfig{})
}

func selectComponent(m *Model, id steps.ID) {
	for i, s := range m.catalog {
		if s.ID == id {
			m.cursor = sidebarOptionCount + i
			m.mainCursor = 0
			return
		}
	}
}

func TestPHPVersionRadio(t *testing.T) {
	m := newTestModel()
	selectComponent(&m, steps.LibPHP)
	rows := m.mainRows()
	if rows[0].kind != rowRadio || rows[0].value != "8.5" {
		t.Fatalf("expected radio 8.5, got %+v", rows[0])
	}
	m.mainToggle(0)
	if m.cfg.PHPVersion != "8.6" {
		t.Fatalf("expected 8.6, got %s", m.cfg.PHPVersion)
	}
	m.mainToggle(0)
	if m.cfg.PHPVersion != "8.4" {
		t.Fatalf("expected wrap to 8.4, got %s", m.cfg.PHPVersion)
	}
}

func TestZTSLockWithSwooleThread(t *testing.T) {
	m := newTestModel()
	selectComponent(&m, steps.LibPHP)
	if m.cfg.ZTS {
		t.Fatal("ZTS should default off")
	}
	// 勾选 Swoole 线程支持：自动启用 ZTS 并锁定。
	threadIdx := -1
	for i, row := range m.mainRows() {
		if row.flag == "--enable-swoole-thread" {
			threadIdx = i
		}
	}
	if threadIdx < 0 {
		t.Fatal("swoole thread option not found")
	}
	m.mainToggle(threadIdx)
	if !m.cfg.ZTS || !m.ztsLocked() {
		t.Fatal("ZTS should be enabled and locked")
	}
	if !m.mainRows()[1].locked {
		t.Fatal("ZTS checkbox should be locked")
	}
	m.mainToggle(1)
	if !m.cfg.ZTS {
		t.Fatal("ZTS must not be changeable while swoole thread is selected")
	}
	// 取消线程支持后解锁。
	m.mainToggle(threadIdx)
	if m.ztsLocked() {
		t.Fatal("ZTS should be unlocked after disabling swoole thread")
	}
	m.mainToggle(1)
	if m.cfg.ZTS {
		t.Fatal("ZTS should be toggleable again")
	}
}

func TestExtensionGroups(t *testing.T) {
	m := newTestModel()
	selectComponent(&m, steps.PHPExt)
	rows := m.mainRows()
	if len(rows) != len(config.DefaultDynamicExtensions) {
		t.Fatalf("expected %d dynamic rows, got %d", len(config.DefaultDynamicExtensions), len(rows))
	}
	// 静态扩展不出现在可操作行中，且默认全部选中。
	for _, e := range config.DefaultStaticExtensions {
		for _, r := range rows {
			if r.label == e.Name {
				t.Fatalf("static extension %s should not be selectable", e.Name)
			}
		}
	}
	m.width = 100
	cols, colWidth := m.extLayout()
	if cols < 2 || colWidth < 13 {
		t.Fatalf("unexpected layout: cols=%d colWidth=%d", cols, colWidth)
	}
	if m.extDynamicAbsY() != 5+topHeight+(len(config.DefaultStaticExtensions)+cols-1)/cols {
		t.Fatalf("unexpected dynamic start Y: %d", m.extDynamicAbsY())
	}
	// 动态扩展可切换。
	before := m.extOn[rows[0].flag]
	m.mainToggle(0)
	if m.extOn[rows[0].flag] == before {
		t.Fatal("dynamic extension toggle had no effect")
	}
}

func TestExtensionMouseClickColumns(t *testing.T) {
	m := newTestModel()
	m.width = 100
	selectComponent(&m, steps.PHPExt)
	cols, colWidth := m.extLayout()
	if cols < 2 {
		t.Fatalf("expected at least 2 columns, got %d", cols)
	}
	targetCol := 1
	before := m.extOn[config.DefaultDynamicExtensions[targetCol].Name]
	msg := tea.MouseMsg{
		Button: tea.MouseButtonLeft,
		X:      extContentX + targetCol*colWidth + 1,
		Y:      m.extDynamicAbsY(),
	}
	m.handleMouse(msg)
	if m.mainCursor != targetCol {
		t.Fatalf("expected cursor %d, got %d", targetCol, m.mainCursor)
	}
	if m.extOn[config.DefaultDynamicExtensions[targetCol].Name] == before {
		t.Fatal("clicking second column did not toggle extension")
	}
}

func TestExtensionArrowNavigation(t *testing.T) {
	m := newTestModel()
	m.width = 80
	selectComponent(&m, steps.PHPExt)
	m.focus = focusMain
	cols, colWidth := m.extLayout()
	if cols < 3 {
		t.Fatalf("expected at least 3 columns at 80 cols, got %d (colWidth=%d)", cols, colWidth)
	}
	press := func(key tea.KeyType) {
		updated, _ := m.Update(tea.KeyMsg{Type: key})
		m = updated.(Model)
	}
	m.mainCursor = 0
	press(tea.KeyRight)
	if m.mainCursor != 1 {
		t.Fatalf("right arrow should move to column 2 (index 1), got %d", m.mainCursor)
	}
	press(tea.KeyRight)
	if m.mainCursor != 2 {
		t.Fatalf("right arrow should move to column 3 (index 2), got %d", m.mainCursor)
	}
	press(tea.KeyLeft)
	if m.mainCursor != 1 {
		t.Fatalf("left arrow should move back to index 1, got %d", m.mainCursor)
	}
	press(tea.KeyDown)
	if m.mainCursor != 1+cols {
		t.Fatalf("down arrow should move by cols=%d, got %d", cols, m.mainCursor)
	}
}

func TestPHPyDefaultAndPythonPackages(t *testing.T) {
	m := newTestModel()
	if m.selected[steps.PHPy] || m.cfg.PHPySelected {
		t.Fatal("phpy should be unselected by default")
	}
	// 在 main 区域勾选 phpy 后，系统库与工具链均增加 python 相关包。
	selectComponent(&m, steps.PHPy)
	m.focus = focusMain
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeySpace})
	m = updated.(Model)
	if !m.phpyEnabled || !m.cfg.PHPySelected {
		t.Fatal("phpy selection should sync to cfg")
	}
	selectComponent(&m, steps.SystemDeps)
	hasPythonDev := false
	for _, r := range m.mainRows() {
		if r.label == "python3-dev" {
			hasPythonDev = true
			break
		}
	}
	if !hasPythonDev {
		t.Fatal("expected python3-dev in system libraries when phpy selected")
	}
	selectComponent(&m, steps.Compiler)
	hasPython := false
	for _, r := range m.mainRows() {
		if r.label == "python3" {
			hasPython = true
			break
		}
	}
	if !hasPython {
		t.Fatal("expected python3 in compiler toolchain when phpy selected")
	}
}

func TestInstalledStatusFromBackground(t *testing.T) {
	m := newTestModel()
	selectComponent(&m, steps.SystemDeps)
	updated, _ := m.Update(installedMsg{"libxml2-dev": true})
	m = updated.(Model)
	found := false
	for _, r := range m.mainRows() {
		if r.label == "libxml2-dev" {
			found = true
			if !strings.Contains(r.reason, "（已安装）") {
				t.Fatalf("expected installed marker in reason, got %q", r.reason)
			}
		}
	}
	if !found {
		t.Fatal("libxml2-dev not found in plan")
	}
}

func TestConfigOptionsInLeftAndMain(t *testing.T) {
	m := newTestModel()
	if len(m.leftItems()) != len(steps.Catalog())+5 {
		t.Fatalf("unexpected left items: %d", len(m.leftItems()))
	}
	press := func(key tea.KeyType) {
		updated, _ := m.Update(tea.KeyMsg{Type: key})
		m = updated.(Model)
	}
	it := m.currentItem()
	if !it.isOption || it.optID != optPath {
		t.Fatalf("expected install path option first, got %+v", it)
	}
	rows := m.mainRows()
	if len(rows) != 1 || rows[0].kind != rowOption || rows[0].value != m.cfg.InstallDir {
		t.Fatalf("expected install path option row in main, got %+v", rows)
	}
	press(tea.KeyEnter)
	if !m.editing {
		t.Fatal("expected editing mode after Enter")
	}
	for _, r := range "/opt/new-typephp" {
		updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyRunes, Runes: []rune{r}})
		m = updated.(Model)
	}
	press(tea.KeyEnter)
	if m.editing || m.cfg.InstallDir != "/opt/new-typephp" {
		t.Fatalf("install path not updated: %q editing=%v", m.cfg.InstallDir, m.editing)
	}
	press(tea.KeyDown)
	if m.currentItem().optID != optProxy {
		t.Fatalf("expected proxy option next, got %+v", m.currentItem())
	}
}

func TestSwoolePgsqlHidesPdoPgsqlInStaticList(t *testing.T) {
	m := newTestModel()
	m.width = 100
	selectComponent(&m, steps.LibPHP)
	idx := -1
	for i, row := range m.mainRows() {
		if row.flag == "--enable-swoole-pgsql" {
			idx = i
			break
		}
	}
	if idx < 0 {
		t.Fatal("swoole pgsql hook option not found")
	}
	m.mainToggle(idx)
	if !m.swooleOn["--enable-swoole-pgsql"] {
		t.Fatal("swoole pgsql hook should be enabled")
	}
	for _, name := range config.StaticExtensionNamesForConfig(m.cfg) {
		if name == "pdo_pgsql" {
			t.Fatal("pdo_pgsql should be hidden when swoole pgsql hook is enabled")
		}
	}
	// 静态列表仍应与动态扩展起始坐标使用同一份配置计算。
	selectComponent(&m, steps.PHPExt)
	view := m.renderMain(max(30, m.width-36), 20, 16)
	if strings.Contains(view, "[x] pdo_pgsql") {
		t.Fatal("pdo_pgsql should not appear in rendered static extensions")
	}
}

func TestIOUringHiddenOnDarwin(t *testing.T) {
	m := newTestModel()
	m.info.OS = "darwin"
	selectComponent(&m, steps.LibPHP)
	for _, row := range m.mainRows() {
		if row.flag == "--enable-iouring" {
			t.Fatal("io_uring option must be hidden on macOS")
		}
	}
}

func TestPkgProxyCheckbox(t *testing.T) {
	m := newTestModel()
	m.cursor = 1 // 代理设置（配置选项第 2 项）
	m.focus = focusMain
	rows := m.mainRows()
	if len(rows) != 2 || rows[1].kind != rowPkgProxy {
		t.Fatalf("proxy settings should show pkg proxy checkbox, got %+v", rows)
	}
	old := m.cfg.PkgProxy
	m.mainCursor = 1
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeySpace})
	m = updated.(Model)
	if m.cfg.PkgProxy != !old {
		t.Fatalf("space should toggle pkg proxy: %v -> %v", old, m.cfg.PkgProxy)
	}
	sc, err := config.LoadSaved()
	if err != nil || sc.PkgProxy == nil || *sc.PkgProxy != m.cfg.PkgProxy {
		t.Fatalf("pkg proxy should be saved: %+v err=%v", sc, err)
	}
}

func TestSidebarGroupOrderAndClickTargets(t *testing.T) {
	m := newTestModel()
	m.width, m.height = 120, 32
	m.cfg.NoSudo = true
	side := m.renderSidebar(32, 20)
	optPos := strings.Index(side, i18n.T("panel.options"))
	listPos := strings.Index(side, i18n.T("panel.list"))
	actPos := strings.Index(side, i18n.T("panel.actions"))
	if !(optPos >= 0 && optPos < listPos && listPos < actPos) {
		t.Fatalf("expected options above list above actions, got %d %d %d", optPos, listPos, actPos)
	}
	items := m.leftItems()
	click := func(y int) {
		updated, _ := m.Update(tea.MouseMsg{Button: tea.MouseButtonLeft, X: 10, Y: y})
		m = updated.(Model)
	}
	click(leftRowY(0, len(m.catalog)))
	if m.currentItem().optID != optPath {
		t.Fatalf("first row should select install path, got %+v", m.currentItem())
	}
	click(leftRowY(3, len(m.catalog)))
	if m.currentItem().compID != steps.Catalog()[0].ID {
		t.Fatalf("component row should select first component, got %+v", m.currentItem())
	}
	click(leftRowY(len(items)-2, len(m.catalog)))
	if m.phase != phaseConfirm {
		t.Fatalf("clicking start-install should show confirmation, got phase %v", m.phase)
	}
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyEnter})
	m = updated.(Model)
	if m.phase != phaseInstall {
		t.Fatalf("Enter on confirmation should start install, got phase %v", m.phase)
	}
}

func TestActionGroupAndStartInstall(t *testing.T) {
	m := newTestModel()
	items := m.leftItems()
	if len(items) != len(steps.Catalog())+5 {
		t.Fatalf("expected 12 left items, got %d", len(items))
	}
	last := items[len(items)-2]
	if !last.isAction || last.actID != actInstall {
		t.Fatalf("expected start-install action, got %+v", last)
	}
	// 使用 --no-sudo 避免测试环境触发 sudo 密码提示。
	m.cfg.NoSudo = true
	m.cursor = len(items) - 2
	_ = m.runAction(actInstall)
	if m.phase != phaseConfirm {
		t.Fatalf("expected confirm phase, got %v", m.phase)
	}
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyEnter})
	m = updated.(Model)
	if m.phase != phaseInstall {
		t.Fatalf("expected install phase after confirmation, got %v", m.phase)
	}
	view := m.View()
	if !strings.Contains(view, "安装步骤") {
		t.Fatalf("expected install steps in main view")
	}
}

func TestScrollLogKeepsOrigin(t *testing.T) {
	m := newTestModel()
	m.height = 32
	for i := 0; i < 100; i++ {
		m.logs = append(m.logs, "line "+strconv.Itoa(i))
	}
	m.logOffset = 0
	m.logFollow = false
	m.scrollLog(5)
	if m.logOffset != 5 {
		t.Fatalf("expected offset 5, got %d", m.logOffset)
	}
	m.logOffset = max(0, len(m.logs)-m.logVisible())
	m.logFollow = true
	m.scrollLog(1)
	if !m.logFollow {
		t.Fatal("scrolling to bottom should re-enable follow")
	}
}

func TestPHPyMainShowsPythonInfo(t *testing.T) {
	m := newTestModel()
	updated, _ := m.Update(pythonMsg(system.PythonInfo{
		Found: true, Executable: "/usr/bin/python3", Version: "3.10.12",
		IncludeDir: "/usr/include/python3.10", Headers: true,
		LibName: "libpython3.10.so", LibPath: "/usr/lib/libpython3.10.so", LibFound: true,
	}))
	m = updated.(Model)
	selectComponent(&m, steps.PHPy)
	rows := m.mainRows()
	if len(rows) != 4 || rows[0].kind != rowPhpyCheck {
		t.Fatalf("expected phpy checkbox + 3 python status rows, got %+v", rows)
	}
	if !strings.Contains(rows[1].label, "3.10.12") || !strings.Contains(rows[2].label, "Python.h") || !strings.Contains(rows[3].label, "libpython3.10.so") {
		t.Fatalf("python status lines incomplete: %+v", rows)
	}
}

func TestZTSEnablesSwooleThread(t *testing.T) {
	m := newTestModel()
	selectComponent(&m, steps.LibPHP)
	m.focus = focusMain
	m.mainCursor = 1 // ZTS checkbox
	if m.cfg.ZTS || m.swooleOn["--enable-swoole-thread"] {
		t.Fatal("ZTS and thread should be off by default")
	}
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeySpace})
	m = updated.(Model)
	if !m.cfg.ZTS || !m.swooleOn["--enable-swoole-thread"] {
		t.Fatal("enabling ZTS should enable swoole thread support")
	}
	if !m.ztsLocked() || !m.mainRows()[1].locked {
		t.Fatal("ZTS should be locked while thread support is on")
	}
}

func TestPackagePlanReactsToMainSelections(t *testing.T) {
	m := newTestModel()
	m.info = system.Info{OS: "linux", Arch: "x64", PkgManager: "apt-get"}
	selectComponent(&m, steps.SystemDeps)
	base := m.mainRows()
	for _, r := range base {
		if strings.Contains(r.label, "libc-ares-dev") || strings.Contains(r.label, "libbrotli-dev") || strings.Contains(r.label, "libzstd-dev") {
			t.Fatalf("optional lib %s should not be in base plan", r.label)
		}
	}
	// 勾选 Swoole 的 c-ares / brotli / zstd。
	selectComponent(&m, steps.LibPHP)
	m.focus = focusMain
	for _, flag := range []string{"--enable-cares", "--enable-brotli", "--enable-zstd"} {
		idx := -1
		for i, r := range m.mainRows() {
			if r.flag == flag {
				idx = i
				break
			}
		}
		if idx < 0 {
			t.Fatalf("flag %s not found", flag)
		}
		m.mainCursor = idx
		updated, _ := m.Update(tea.KeyMsg{Type: tea.KeySpace})
		m = updated.(Model)
	}
	// 勾选动态扩展 ffi / readline。
	selectComponent(&m, steps.PHPExt)
	m.focus = focusMain
	for _, name := range []string{"ffi", "readline"} {
		idx := -1
		for i, r := range m.mainRows() {
			if r.label == name {
				idx = i
				break
			}
		}
		if idx < 0 {
			t.Fatalf("dynamic ext %s not found", name)
		}
		m.mainCursor = idx
		updated, _ := m.Update(tea.KeyMsg{Type: tea.KeySpace})
		m = updated.(Model)
	}
	selectComponent(&m, steps.SystemDeps)
	after := m.mainRows()
	found := map[string]bool{}
	for _, r := range after {
		found[r.label] = true
	}
	for _, want := range []string{"libc-ares-dev", "libbrotli-dev", "libzstd-dev", "libffi-dev", "libreadline-dev"} {
		if !found[want] {
			t.Fatalf("expected %s in system deps after selection", want)
		}
	}
}

func TestInstallFailureExitsInstallingPhase(t *testing.T) {
	m := newTestModel()
	m.cfg.DryRun = true
	m.cfg.NoSudo = true
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyDown})
	m = updated.(Model) // cursor -> 编译器工具链
	_ = m.runAction(actInstall)
	_ = m.confirmStart()
	if m.phase != phaseInstall {
		t.Fatalf("expected install phase, got %v", m.phase)
	}
	// 模拟下载/编译失败事件。
	updated, _ = m.Update(steps.Event{
		StepID: steps.LibPHP,
		Status: steps.Failed,
		Err:    errors.New("下载源码 swoole-src 失败"),
	})
	m = updated.(Model)
	if m.phase != phaseDone {
		t.Fatalf("failure should end install phase, got %v", m.phase)
	}
	if strings.Contains(m.View(), "安装中") {
		t.Fatal("footer should not keep showing installing after failure")
	}
	for _, step := range m.catalog {
		if step.ID == steps.PHPy && !m.phpyEnabled {
			continue
		}
		if m.status[step.ID] == steps.Pending {
			t.Fatalf("remaining step %s should be marked Skipped", step.ID)
		}
	}
	if m.events != nil {
		t.Fatal("failed install should stop consuming events")
	}
	// 即使编辑/密码输入状态意外残留，失败后按 q 也必须退出。
	m.editing = true
	m.sudoPrompt = true
	updated, cmd := m.Update(tea.KeyMsg{Type: tea.KeyRunes, Runes: []rune("q")})
	m = updated.(Model)
	if !m.quitting || cmd == nil || cmd() != tea.Quit() {
		t.Fatalf("q after failure should quit: quitting=%v cmd=%v", m.quitting, cmd)
	}
}

func TestStartInstallSavesOptions(t *testing.T) {
	t.Setenv("XDG_CONFIG_HOME", t.TempDir())
	m := newTestModel()
	m.cfg.InstallDir = "/opt/saved-typephp"
	m.cfg.Proxy = "http://proxy:8080"
	m.cfg.Jobs = 3
	m.cfg.ZTS = true
	m.swooleOn["--enable-swoole-thread"] = true
	m.phpVerIdx = 2 // 8.6
	m.swooleOn["--enable-cares"] = true
	m.extOn["redis"] = true
	m.phpyEnabled = true
	_ = m.runAction(actInstall)

	saved, err := config.LoadSaved()
	if err != nil {
		t.Fatal(err)
	}
	if saved.InstallDir == nil || *saved.InstallDir != "/opt/saved-typephp" ||
		saved.Proxy == nil || *saved.Proxy != "http://proxy:8080" ||
		saved.Jobs == nil || *saved.Jobs != 3 ||
		saved.PHPVersion == nil || *saved.PHPVersion != "8.6" ||
		saved.ZTS == nil || !*saved.ZTS {
		t.Fatalf("basic options not saved: dir=%v proxy=%v jobs=%v php=%v zts=%v",
			ptrStr(saved.InstallDir), ptrStr(saved.Proxy), ptrInt(saved.Jobs), ptrStr(saved.PHPVersion), ptrBool(saved.ZTS))
	}
	if !containsString(saved.SwooleOptions, "--enable-cares") ||
		!containsString(saved.SwooleOptions, "--enable-swoole-thread") ||
		!containsString(saved.DynamicExtensions, "redis") ||
		!containsString(saved.Selected, string(steps.PHPy)) {
		t.Fatalf("selection not saved: %+v", saved)
	}
}

func ptrStr(p *string) string  { if p == nil { return "<nil>" }; return *p }
func ptrInt(p *int) int        { if p == nil { return -1 }; return *p }
func ptrBool(p *bool) bool     { if p == nil { return false }; return *p }

func TestStartInstallReleasesMouse(t *testing.T) {
	m := newTestModel()
	m.cfg.NoSudo = true
	cmd := m.confirmStart()
	if cmd == nil {
		t.Fatal("expected command")
	}
	found := false
	var check func(tea.Msg)
	check = func(msg tea.Msg) {
		if msg == nil {
			return
		}
		if strings.Contains(fmt.Sprintf("%T", msg), "disableMouseMsg") {
			found = true
		}
		if batch, ok := msg.(tea.BatchMsg); ok {
			for _, c := range batch {
				check(c())
			}
		}
	}
	check(cmd())
	if !found {
		t.Fatal("starting install should disable mouse capture for text selection")
	}
}

func TestInstallLogWrapsLongLines(t *testing.T) {
	m := newTestModel()
	m.width, m.height = 120, 32
	m.phase = phaseInstall
	long := "$ ./configure --prefix=/opt/typephp/php-8.5 " + strings.Repeat("--enable-foo ", 40)
	m.logs = []string{long}
	wrapped := m.wrappedLogs()
	if len(wrapped) < 2 {
		t.Fatalf("expected long log line to wrap, got %d lines", len(wrapped))
	}
	if strings.Join(wrapped, "") != long {
		t.Fatal("wrapping lost or altered log content")
	}
	view := m.View()
	if got := lipgloss.Height(view); got != m.height {
		t.Fatalf("wrapped log changed view height: %d != %d", got, m.height)
	}
	if !strings.Contains(view, "--enable-foo") {
		t.Fatalf("expected wrapped command visible in view")
	}
	// 可见窗口应包含长命令末尾内容，而不是被截断。
	m.height = 60
	m.scrollLog(100)
	last := wrapped[len(wrapped)-1]
	if !strings.Contains(m.View(), strings.TrimSpace(last)) {
		t.Fatalf("expected tail of wrapped log visible after scroll: %q", last)
	}
}

func TestViewHeightFitsTerminal(t *testing.T) {
	for _, h := range []int{24, 32, 40} {
		for _, phase := range []phase{phaseSelect, phaseConfirm, phaseSudo, phaseInstall, phaseDone} {
			m := newTestModel()
			m.width, m.height = 120, h
			m.phase = phase
			for i := 0; i < 60; i++ {
				m.logs = append(m.logs, fmt.Sprintf("log line %d", i))
			}
			view := m.View()
			if got := lipgloss.Height(view); got != h {
				t.Errorf("phase=%v height=%d: View renders %d lines, want %d", phase, h, got, h)
			}
			bodyTotal := max(6, m.height-topHeight-1)
			left := m.renderSidebar(32, bodyTotal-2)
			var right string
			if phase == phaseConfirm {
				right = m.renderConfirm(max(30, m.width-32-4), bodyTotal-2)
			} else {
				right = m.renderMain(max(30, m.width-32-4), bodyTotal-2, max(1, bodyTotal-4))
			}
			if lipgloss.Height(left) != lipgloss.Height(right) {
				t.Errorf("phase=%v height=%d: left=%d right=%d", phase, h, lipgloss.Height(left), lipgloss.Height(right))
			}
		}
	}
}

func TestConfirmSummaryShowsInstallPlan(t *testing.T) {
	m := newTestModel()
	m.width, m.height = 120, 32
	m.cfg.NoSudo = true
	m.cfg.SwooleEnabled = true
	m.extOn["redis"] = true
	m.extOn["gd"] = true
	m.swooleOn["--enable-swoole-pgsql"] = true
	_ = m.runAction(actInstall)
	if m.phase != phaseConfirm {
		t.Fatalf("expected confirm phase, got %v", m.phase)
	}
	view := m.View()
	for _, want := range []string{
		i18n.T("confirm.title"),
		i18n.T("confirm.config"),
		i18n.T("confirm.packages", m.info.PkgManager),
		i18n.T("confirm.button"),
		"8.5",
	} {
		if !strings.Contains(view, want) {
			t.Errorf("confirm view missing %q", want)
		}
	}
	var all strings.Builder
	for off := 0; off <= len(m.confirmRows()); off += m.confirmVisible() {
		m.confirmOffset = off
		all.WriteString(m.View())
	}
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyRunes, Runes: []rune("G")})
	m = updated.(Model)
	all.WriteString(m.View())
	for _, want := range []string{
		i18n.T("confirm.static"),
		i18n.T("confirm.dynamic"),
		i18n.T("confirm.swoole"),
		i18n.T("confirm.configure"),
		i18n.T("confirm.button"),
		"redis", "--enable-swoole-pgsql", "./configure",
	} {
		if !strings.Contains(all.String(), want) {
			t.Errorf("confirm view missing %q", want)
		}
	}
	// 按 Esc 返回配置界面，Enter 进入安装。
	updated, _ = m.Update(tea.KeyMsg{Type: tea.KeyEsc})
	m = updated.(Model)
	if m.phase != phaseSelect {
		t.Fatalf("Esc should return to select, got %v", m.phase)
	}
	_ = m.runAction(actInstall)
	updated, _ = m.Update(tea.KeyMsg{Type: tea.KeyEnter})
	m = updated.(Model)
	if m.phase != phaseInstall {
		t.Fatalf("Enter should start install, got %v", m.phase)
	}
}

func TestConfirmCleanupButtons(t *testing.T) {
	base := t.TempDir()
	m := newTestModel()
	m.width, m.height = 120, 32
	m.cfg.InstallDir = base
	m.cfg.PHPVersion = "8.5"
	m.cfg.NoSudo = true
	phpDir := filepath.Join(base, "php-8.5")
	phpSrc := filepath.Join(base, "src", "php-src")
	for _, dir := range []string{filepath.Join(phpDir, "bin"), phpSrc} {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(filepath.Join(phpDir, "bin", "php"), []byte("x"), 0o755); err != nil {
		t.Fatal(err)
	}
	phpxSrc := filepath.Join(base, "src", "phpx")
	if err := os.MkdirAll(phpxSrc, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(phpSrc, "configure"), []byte("x"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(phpxSrc, "CMakeLists.txt"), []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"php-src.tar.gz", "php-src.tar.gz.sha256", "phpx.tar.gz"} {
		if err := os.WriteFile(filepath.Join(base, "src", name), []byte("x"), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	_ = m.runAction(actInstall)
	press := func(s string) {
		updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyRunes, Runes: []rune(s)})
		m = updated.(Model)
	}
	view := m.View()
	for _, want := range []string{i18n.T("confirm.button"), i18n.T("confirm.btn_clean_php"), i18n.T("confirm.btn_clean_src")} {
		if !strings.Contains(view, want) {
			t.Fatalf("confirm button bar missing %q: %s", want, view)
		}
	}
	press("2")
	if m.confirmClean != "php" {
		t.Fatalf("expected php cleanup confirmation, got %q", m.confirmClean)
	}
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyEnter})
	m = updated.(Model)
	if _, err := os.Stat(phpDir); !os.IsNotExist(err) {
		t.Fatal("PHP build directory should be deleted")
	}
	if !strings.Contains(m.confirmMessage, "已删除 PHP 编译目录") {
		t.Fatalf("expected cleanup result message, got %q", m.confirmMessage)
	}
	press("3")
	if m.confirmClean != "sources" {
		t.Fatalf("expected sources selection, got %q", m.confirmClean)
	}
	view = m.View()
	for _, want := range []string{"php", "swoole", "phpx", "typephp"} {
		if !strings.Contains(view, want) {
			t.Fatalf("source package %q missing in view: %s", want, view)
		}
	}
	// 默认勾选 php，应一次删除其源码目录、tar.gz 与 sha256。
	if !m.cleanSelected["php"] {
		t.Fatal("php should be selected by default")
	}
	updated, _ = m.Update(tea.KeyMsg{Type: tea.KeyEnter})
	m = updated.(Model)
	if m.confirmClean != "sources-apply" {
		t.Fatalf("expected sources-apply confirmation, got %q", m.confirmClean)
	}
	updated, _ = m.Update(tea.KeyMsg{Type: tea.KeyEnter})
	m = updated.(Model)
	for _, name := range []string{"php-src", "php-src.tar.gz", "php-src.tar.gz.sha256"} {
		if _, err := os.Stat(filepath.Join(base, "src", name)); !os.IsNotExist(err) {
			t.Fatalf("%s should be deleted", name)
		}
	}
	for _, name := range []string{"phpx", "phpx.tar.gz"} {
		if _, err := os.Stat(filepath.Join(base, "src", name)); err != nil {
			t.Fatalf("unselected %s should be kept: %v", name, err)
		}
	}
}

func TestConfirmButtonsThreeColumnsFit(t *testing.T) {
	m := newTestModel()
	m.width, m.height = 120, 32
	_ = m.runAction(actInstall)
	w := max(30, m.width-32-4)
	for sel := 0; sel < 3; sel++ {
		m.confirmButton = sel
		view := m.renderConfirm(w, m.height-topHeight-1-2)
		lines := strings.Split(view, "\n")
		buttonLine := lines[len(lines)-2]
		if got := lipgloss.Width(buttonLine); got > w+2 {
			t.Fatalf("selected=%d button row overflows panel: width=%d panel=%d", sel, got, w+2)
		}
		if strings.Trim(stripANSI(lines[len(lines)-3]), "│ \t") != "" {
			t.Fatalf("expected blank padding line above buttons, got %q", stripANSI(lines[len(lines)-3]))
		}
		plain := stripANSI(buttonLine)
		for _, label := range []string{"[1]", "[2]", "[3]"} {
			if !strings.Contains(plain, label) {
				t.Fatalf("selected=%d button column missing %q: %s", sel, label, plain)
			}
		}
	}
}

func TestConfirmSudoPhaseShowsPasswordPrompt(t *testing.T) {
	m := newTestModel()
	m.width, m.height = 120, 32
	m.phase = phaseSudo
	m.sudoPrompt = true
	view := m.View()
	if !strings.Contains(view, i18n.T("panel.sudo_title")) || !strings.Contains(view, i18n.T("panel.sudo_prompt")) {
		t.Fatalf("sudo password prompt should be visible: %s", view)
	}
	if strings.Contains(view, i18n.T("confirm.button")) {
		t.Fatal("confirm button should not be shown while entering sudo password")
	}
	updated, _ := m.Update(tea.KeyMsg{Type: tea.KeyEsc})
	m = *updated.(*Model)
	if m.phase != phaseConfirm || m.sudoPrompt {
		t.Fatalf("Esc should return to confirmation: phase=%v sudoPrompt=%v", m.phase, m.sudoPrompt)
	}
}

func TestPhaseElapsedAndJumpToLatestLog(t *testing.T) {
	m := newTestModel()
	m.width, m.height = 120, 32
	m.cfg.NoSudo = true
	_ = m.runAction(actInstall)
	_ = m.confirmStart()
	updated, _ := m.Update(steps.Event{StepID: steps.LibPHP, Status: steps.Running, Line: "begin"})
	m = updated.(Model)
	m.phaseStart[steps.LibPHP] = time.Now().Add(-5 * time.Second)
	updated, _ = m.Update(steps.Event{StepID: steps.LibPHP, Status: steps.Done, Line: "done"})
	m = updated.(Model)
	if m.phaseElapsed[steps.LibPHP] < 5*time.Second {
		t.Fatalf("expected elapsed duration recorded, got %v", m.phaseElapsed[steps.LibPHP])
	}
	if !strings.Contains(m.View(), "5s") {
		t.Fatalf("expected elapsed time in view")
	}
	for i := 0; i < 80; i++ {
		m.logs = append(m.logs, fmt.Sprintf("log %d", i))
	}
	m.logOffset = 0
	m.logFollow = false
	updated, _ = m.Update(tea.KeyMsg{Type: tea.KeyRunes, Runes: []rune("G")})
	m = updated.(Model)
	if !m.logFollow {
		t.Fatal("G should restore auto-follow")
	}
	if m.logOffset != max(0, m.logTotal()-m.logVisible()) {
		t.Fatalf("G should jump to latest log: offset=%d want=%d", m.logOffset, max(0, m.logTotal()-m.logVisible()))
	}
}

func TestLogTwoTierStorageAndScrollPerformance(t *testing.T) {
	m := newTestModel()
	m.width, m.height = 120, 32
	m.phase = phaseInstall
	store, err := logstore.New(filepath.Join(t.TempDir(), "install.log"))
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	m.logStore = store
	const total = 5000
	for i := 0; i < total; i++ {
		m.appendLog(fmt.Sprintf("line %d", i))
	}
	if len(m.logs) != memLogLimit {
		t.Fatalf("memory should keep %d lines, got %d", memLogLimit, len(m.logs))
	}
	if store.DiskLines() != total-memLogLimit {
		t.Fatalf("disk should hold %d lines, got %d", total-memLogLimit, store.DiskLines())
	}
	if m.logTotal() != total {
		t.Fatalf("total lines mismatch: %d", m.logTotal())
	}
	if got := m.logLines(0, 2); len(got) != 2 || got[0] != "line 0" || got[1] != "line 1" {
		t.Fatalf("old disk lines mismatch: %v", got)
	}
	if got := m.logLines(4998, 2); len(got) != 2 || got[0] != "line 4998" || got[1] != "line 4999" {
		t.Fatalf("recent memory lines mismatch: %v", got)
	}
	// 翻页与渲染应只处理可见窗口，不受总行数影响。
	start := time.Now()
	for i := 0; i < 100; i++ {
		m.scrollLog(-10)
		_ = m.View()
		m.scrollLog(10)
	}
	perOp := time.Since(start) / 200
	if perOp > 20*time.Millisecond {
		t.Fatalf("scroll/render too slow with %d lines: %v per op", total, perOp)
	}
	// 滚动到历史区域后渲染不应越界（回归：wrapped[start:end] 使用原始行索引）。
	m.logOffset = 4900
	view := m.View()
	if !strings.Contains(view, "line 4900") {
		t.Fatalf("expected historical line 4900 in view")
	}
}
