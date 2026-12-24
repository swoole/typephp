package tui

import (
	"strconv"
	"regexp"
	"fmt"
	"strings"

tea "github.com/charmbracelet/bubbletea"
	"testing"

	"github.com/charmbracelet/lipgloss"
	"github.com/muesli/termenv"
	"github.com/swoole/typephp/installer/internal/config"
	"github.com/swoole/typephp/installer/internal/system"
	"github.com/swoole/typephp/installer/internal/steps"
)

var reANSI = regexp.MustCompile(`\x1b\[[0-9;?]*[a-zA-Z]`)

func TestSelectedRowHasFullBackground(t *testing.T) {
	lipgloss.SetColorProfile(termenv.TrueColor)
	defer lipgloss.SetColorProfile(termenv.Ascii)
	rendered := selectedBarStyle.Width(28).Render("▸ [x] build-essential")
	if !strings.Contains(rendered, "48;2;") {
		t.Fatalf("expected background ANSI code, got %q", rendered)
	}
	// 文字部分必须在同一个带背景色的 SGR 段内，不能有内层 ANSI 重置。
	openSeq := "\x1b[1;38;2;187;154;247;48;2;51;58;92m"
	if !strings.Contains(rendered, openSeq+"▸ [x] build-essential\x1b[0m") {
		t.Fatalf("text is not fully covered by background SGR: %q", rendered)
	}
}

func TestPackageRowsShowDescriptionAndInstalled(t *testing.T) {
	m := newTestModel()
	selectComponent(&m, steps.SystemDeps)
	updated, _ := m.Update(installedMsg{"libxml2-dev": true})
	m = updated.(Model)
	found := false
	for _, r := range m.mainRows() {
		if r.label == "libxml2-dev" {
			found = true
			plain, _ := m.renderRowPair(100, r)
			if !strings.Contains(plain, "基础系统库") || !strings.Contains(plain, "（已安装）") {
				t.Fatalf("expected description and installed marker, got %q", plain)
			}
		}
	}
	if !found {
		t.Fatal("libxml2-dev not found")
	}
}

func teaWindowSize(w, h int) tea.Msg { return tea.WindowSizeMsg{Width: w, Height: h} }
func splitLines(s string) []string { return strings.Split(s, "\n") }
func repr(s string) string { return fmt.Sprintf("%q", s) }

func TestViewHasTopBanner(t *testing.T) {
	lipgloss.SetColorProfile(termenv.TrueColor)
	defer lipgloss.SetColorProfile(termenv.Ascii)
	m := newTestModel()
	updated, _ := m.Update(teaWindowSize(100, 32))
	m = updated.(Model)
	view := m.View()
	if !strings.Contains(view, "TypePHP 安装器 "+config.Version) {
		t.Fatalf("missing top banner title/version in view: %q", view[:min(200, len(view))])
	}
	if strings.Count(view, "╭") < 3 {
		t.Fatalf("expected top, left, main panels with borders")
	}
	lines := strings.Split(view, "\n")
	if len(lines) > m.height {
		t.Fatalf("view has %d lines, exceeds terminal height %d (top banner would be clipped)", len(lines), m.height)
	}
	for i, l := range lines {
		if w := lipgloss.Width(l); w > m.width {
			t.Fatalf("line %d width %d exceeds terminal width %d", i, w, m.width)
		}
	}
}

func TestViewFitsTerminalWidth(t *testing.T) {
	lipgloss.SetColorProfile(termenv.TrueColor)
	defer lipgloss.SetColorProfile(termenv.Ascii)
	for _, width := range []int{80, 100, 120} {
		m := newTestModel()
		updated, _ := m.Update(teaWindowSize(width, 32))
		m = updated.(Model)
		updated, _ = m.Update(pythonMsg(system.PythonInfo{
			Found: true, Executable: "/usr/bin/python3", Version: "3.10.12",
			IncludeDir: "/usr/include/python3.10", Headers: true,
			LibName: "libpython3.10.so", LibPath: "/usr/lib/x86_64-linux-gnu/libpython3.10.so", LibFound: true,
		}))
		m = updated.(Model)
		selectComponent(&m, steps.PHPy)
		for i, line := range strings.Split(m.View(), "\n") {
			if w := lipgloss.Width(line); w > width {
				t.Fatalf("width=%d line %d has width %d: %q", width, i, w, reANSI.ReplaceAllString(line, ""))
			}
		}
	}
}

func TestInstallViewHeightBalanced(t *testing.T) {
	lipgloss.SetColorProfile(termenv.TrueColor)
	defer lipgloss.SetColorProfile(termenv.Ascii)
	m := newTestModel()
	updated, _ := m.Update(teaWindowSize(100, 32))
	m = updated.(Model)
	for i := 0; i < 80; i++ {
		m.logs = append(m.logs, "line "+strconv.Itoa(i))
	}
	_ = m.runAction(actInstall)
	_ = m.confirmStart()
	lines := strings.Split(m.View(), "\n")
	if len(lines) > m.height {
		t.Fatalf("install view has %d lines, exceeds height %d", len(lines), m.height)
	}
	if !strings.Contains(m.View(), "滚动") {
		t.Fatal("expected scroll status in install view")
	}
}
