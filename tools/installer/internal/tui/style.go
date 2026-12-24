package tui

import "github.com/charmbracelet/lipgloss"

var (
	colorAccent   = lipgloss.Color("#7DCFFF")
	colorSelected = lipgloss.Color("#BB9AF7")
	colorOK       = lipgloss.Color("#9ECE6A")
	colorErr      = lipgloss.Color("#F7768E")
	colorMuted    = lipgloss.Color("#565F89")
	colorBorder   = lipgloss.Color("#414868")
	colorText     = lipgloss.Color("#C0CAF5")

	titleStyle = lipgloss.NewStyle().
			Bold(true).
			Foreground(colorAccent).
			Padding(0, 1)
	headerStyle = lipgloss.NewStyle().
			Foreground(colorMuted).
			Padding(0, 1)
	topStyle = lipgloss.NewStyle().
			Border(lipgloss.RoundedBorder()).
			BorderForeground(colorAccent).
			Foreground(colorAccent).
			Background(lipgloss.Color("#1E2030")).
			Bold(true).
			Padding(0, 1)
	panelStyle = lipgloss.NewStyle().
			Border(lipgloss.RoundedBorder()).
			BorderForeground(colorBorder).
			Padding(0, 1)
	activeRowStyle = lipgloss.NewStyle().
			Foreground(colorSelected).
			Bold(true)
	selectedBarStyle = lipgloss.NewStyle().
			Foreground(colorSelected).
			Background(lipgloss.Color("#333A5C")).
			Bold(true)
	rowStyle = lipgloss.NewStyle().
			Foreground(colorText)
	mutedStyle = lipgloss.NewStyle().
			Foreground(colorMuted)
	okStyle = lipgloss.NewStyle().
			Foreground(colorOK)
	errStyle = lipgloss.NewStyle().
			Foreground(colorErr)
	statusStyle = lipgloss.NewStyle().
			Foreground(colorMuted).
			Padding(0, 1)
)
