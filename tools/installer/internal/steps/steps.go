package steps

import "github.com/swoole/typephp/installer/internal/i18n"

// ID 唯一标识一个安装组件。
type ID string

const (
	SystemDeps ID = "system-deps"
	Compiler   ID = "compiler"
	LibPHP     ID = "libphp"
	LibPHPX    ID = "libphpx"
	PHPExt     ID = "php-ext"
	PHPy       ID = "phpy"
	TPC        ID = "tpc"
)

// Step 描述 TUI 清单中的一项（全部从源码编译）。
type Step struct {
	ID          ID
	Title       string
	Description string
}

// Catalog 返回固定顺序的安装组件清单（按当前语言生成标题与描述）。
func Catalog() []Step {
	return []Step{
		{ID: SystemDeps, Title: i18n.T("step.system-deps.title"), Description: i18n.T("step.system-deps.desc")},
		{ID: Compiler, Title: i18n.T("step.compiler.title"), Description: i18n.T("step.compiler.desc")},
		{ID: LibPHP, Title: i18n.T("step.libphp.title"), Description: i18n.T("step.libphp.desc")},
		{ID: LibPHPX, Title: i18n.T("step.libphpx.title"), Description: i18n.T("step.libphpx.desc")},
		{ID: PHPExt, Title: i18n.T("step.php-ext.title"), Description: i18n.T("step.php-ext.desc")},
		{ID: PHPy, Title: i18n.T("step.phpy.title"), Description: i18n.T("step.phpy.desc")},
		{ID: TPC, Title: i18n.T("step.tpc.title"), Description: i18n.T("step.tpc.desc")},
	}
}
