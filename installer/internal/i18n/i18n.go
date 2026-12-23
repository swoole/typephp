package i18n

import (
	"fmt"
	"os"
	"strings"
)

// Lang 表示界面语言。
type Lang string

const (
	ZH Lang = "zh"
	EN Lang = "en"
)

var current Lang = ZH

// Detect 从 TPI_LANG 探测语言，默认中文。
func Detect() Lang {
	v := strings.ToLower(strings.TrimSpace(os.Getenv("TPI_LANG")))
	if strings.HasPrefix(v, "en") {
		return EN
	}
	return ZH
}

// Set 设置当前语言。
func Set(l Lang) {
	if l == EN {
		current = EN
	} else {
		current = ZH
	}
}

// Current 返回当前语言。
func Current() Lang { return current }

// Toggle 在中英文之间切换并返回新语言。
func Toggle() Lang {
	if current == ZH {
		Set(EN)
	} else {
		Set(ZH)
	}
	return current
}

// T 返回当前语言的文案并格式化参数。
func T(key string, args ...any) string {
	msg, ok := messages[key][current]
	if !ok {
		msg = key
	}
	if len(args) == 0 {
		return msg
	}
	return fmt.Sprintf(msg, args...)
}

var messages = map[string]map[Lang]string{
	"app.title":         {ZH: "TypePHP 安装器", EN: "TypePHP Installer"},
	"panel.list":        {ZH: "组件清单", EN: "Components"},
	"panel.options":     {ZH: "配置选项", EN: "Configuration"},
	"panel.actions":     {ZH: "执行操作", EN: "Actions"},
	"act.install":       {ZH: "开始安装", EN: "Start Installation"},
	"act.quit":          {ZH: "取消退出", EN: "Cancel & Quit"},
	"act.install_hint":  {ZH: "按 Enter 或空格开始从源码编译安装（需管理员权限时先输入 sudo 密码）", EN: "Press Enter or Space to build and install from source"},
	"act.quit_hint":     {ZH: "按 Enter 或空格退出 TypePHP 安装器", EN: "Press Enter or Space to exit"},
	"panel.install_steps": {ZH: "安装步骤", EN: "Installation Steps"},
	"panel.sudo_title":    {ZH: "需要管理员权限", EN: "Administrator Privileges Required"},
	"panel.sudo_prompt":   {ZH: "请输入 sudo 密码：", EN: "Enter sudo password: "},
	"panel.sudo_hint":     {ZH: "Enter 确认 · Esc 取消（密码不回显、不保存）", EN: "Enter confirm · Esc cancel (not echoed or saved)"},
	"opt.install_path":  {ZH: "安装路径", EN: "Install Path"},
	"opt.proxy":         {ZH: "代理设置", EN: "Proxy"},
	"opt.pkg_proxy":     {ZH: "包管理器使用代理（apt/brew/dnf/yum）", EN: "Use proxy for package manager (apt/brew/dnf/yum)"},
	"opt.jobs":          {ZH: "并发设置", EN: "Build Jobs"},
	"opt.phpy_enable":   {ZH: "启用 phpy（Python 桥接）", EN: "Enable phpy (Python Bridge)"},
	"py.not_found":      {ZH: "Python: 未安装", EN: "Python: not installed"},
	"py.runtime":        {ZH: "Python: %s (%s)", EN: "Python: %s (%s)"},
	"py.headers_unknown":{ZH: "python-dev: 无法检测（Python 未安装）", EN: "python-dev: unknown (Python missing)"},
	"py.headers_ok":     {ZH: "python-dev: 已安装 (Python.h: %s)", EN: "python-dev: installed (Python.h: %s)"},
	"py.headers_missing":{ZH: "python-dev: 未安装（缺少 Python.h，需安装 python3-dev）", EN: "python-dev: missing (Python.h not found; install python3-dev)"},
	"py.lib_unknown":    {ZH: "libpython: 无法检测", EN: "libpython: unknown"},
	"py.lib_ok":         {ZH: "libpython: %s 已找到 (%s)", EN: "libpython: %s found (%s)"},
	"py.lib_missing":    {ZH: "libpython: 未找到 %s", EN: "libpython: %s not found"},
	"opt.proxy_none":    {ZH: "未设置", EN: "none"},
	"panel.source":      {ZH: "来源: %s   云端预编译: %v   源码编译: %v", EN: "Source: %s   Prebuilt: %v   Build from source: %v"},
	"panel.summary":     {ZH: "Swoole 选项: %s  |  动态扩展: %s", EN: "Swoole opts: %s  |  Dynamic ext: %s"},
	"panel.php_ver":       {ZH: "PHP 版本: %s    ZTS: %v", EN: "PHP version: %s    ZTS: %v"},
	"panel.php_ver_label": {ZH: "PHP 版本（单选）", EN: "PHP Version (radio)"},
	"ext.group_static":    {ZH: "静态扩展（默认编入 libphp.so，已锁定）", EN: "Static Extensions (built into libphp.so, locked)"},
	"ext.group_dynamic":   {ZH: "动态扩展（←→ 跨列 · ↑↓ 换行 · 空格/点击 勾选）", EN: "Dynamic Extensions (←→ col · ↑↓ row · space/click toggle)"},
	"panel.zts_label":     {ZH: "ZTS 线程安全（--enable-zts）", EN: "ZTS (--enable-zts)"},
	"panel.zts_locked":    {ZH: "ZTS 线程安全（Swoole 线程支持要求，已锁定）", EN: "ZTS (required by Swoole thread support, locked)"},
	"panel.swoole_opts": {ZH: "Swoole 编译选项", EN: "Swoole Build Options"},
	"panel.ext_list":    {ZH: "PHP 扩展（静态锁定 + 动态可选）", EN: "PHP Extensions (static locked + dynamic optional)"},
	"panel.no_config":   {ZH: "此组件无需额外配置", EN: "No extra configuration for this component"},
	"panel.path_prompt": {ZH: "输入安装路径：", EN: "Enter install prefix:"},
	"panel.proxy_prompt": {ZH: "输入代理 URL（留空清除）：", EN: "Enter proxy URL (blank to clear):"},
	"panel.proxy_on":     {ZH: "proxy: on", EN: "proxy: on"},
	"panel.proxy_off":    {ZH: "proxy: off", EN: "proxy: off"},
	"panel.path_hint":   {ZH: "Enter 确认 · Esc 取消 · Backspace 删除", EN: "Enter confirm · Esc cancel · Backspace delete"},
	"panel.paste_hint":  {ZH: "Enter 保存 · Esc 取消 · Ctrl+Shift+V / Cmd+V 粘贴", EN: "Enter save · Esc cancel · Ctrl+Shift+V / Cmd+V paste"},
	"footer.install":    {ZH: "安装中… · G/End 跳到最新日志 · q/Ctrl+C 中断", EN: "Installing… · G/End jump to latest · q/Ctrl+C abort"},
	"footer.done":       {ZH: "G/End 跳到最新日志 · q 退出", EN: "G/End jump to latest · q quit"},
	"footer.confirm":    {ZH: "↑↓/滚轮 滚动 · ←→ 切换按钮 · Enter 执行 · Esc 返回", EN: "↑↓/wheel scroll · ←→ switch button · Enter run · Esc back"},
	"confirm.title":     {ZH: "安装前确认", EN: "Installation Summary"},
	"confirm.config":    {ZH: "基本配置", EN: "Configuration"},
	"confirm.packages":  {ZH: "即将安装的软件包（%s）", EN: "Packages to install (%s)"},
	"confirm.all_ready": {ZH: "系统库与编译工具均已安装，无需新装系统包", EN: "All system libraries and build tools are installed"},
	"confirm.static":    {ZH: "静态扩展（编入 libphp.so）", EN: "Static extensions (built into libphp.so)"},
	"confirm.dynamic":   {ZH: "动态扩展（.so）", EN: "Dynamic extensions (.so)"},
	"confirm.swoole":    {ZH: "Swoole 选项", EN: "Swoole options"},
	"confirm.configure": {ZH: "即将执行的 configure 命令", EN: "configure command to run"},
	"confirm.button":       {ZH: "确定开始安装", EN: "Confirm & Start Installation"},
	"confirm.btn_clean_php": {ZH: "清理 PHP 编译", EN: "Clean PHP Build"},
	"confirm.btn_clean_src": {ZH: "清理源码包", EN: "Clean Sources"},
	"confirm.clean_php_q":   {ZH: "确认删除 PHP 编译目录 %s ？", EN: "Delete PHP build directory %s?"},
	"confirm.clean_src_q":   {ZH: "确认删除 php-src / Swoole / phpx / TypePHP 等源码与压缩包？", EN: "Delete downloaded sources and archives (php-src, Swoole, phpx, TypePHP)?"},
	"confirm.clean_src_sel": {ZH: "选择要清理的源码包（删除源码目录 + tar.gz + sha256）", EN: "Select sources to clean (dir + tar.gz + sha256)"},
	"confirm.clean_src_apply": {ZH: "确认删除选中的 %d 项？ [Enter] 确认 [Esc] 返回", EN: "Delete %d selected item(s)? [Enter] confirm [Esc] back"},
	"confirm.clean_src_empty": {ZH: "src 目录下没有可清理的源码包", EN: "No cleanable sources under src"},
	"confirm.clean_sel_hint": {ZH: "空格 选择 · a 全选 · Enter 删除所选 · Esc 返回", EN: "space select · a all · Enter delete · Esc back"},
	"confirm.clean_yes":     {ZH: "Enter 确认删除 · Esc 取消", EN: "Enter delete · Esc cancel"},
	"confirm.clean_done_php": {ZH: "已删除 PHP 编译目录: %s", EN: "Removed PHP build directory: %s"},
	"confirm.clean_done_src": {ZH: "已清理源码: %s", EN: "Cleaned sources: %s"},
	"confirm.clean_fail":    {ZH: "清理失败: %v", EN: "Cleanup failed: %v"},
	"confirm.hint":      {ZH: "Enter 确定开始 · Esc 返回修改", EN: "Enter start · Esc back"},
	"status.elapsed":    {ZH: "耗时 %s", EN: "elapsed %s"},
	"status.total":      {ZH: "总耗时 %s", EN: "total %s"},
	"status.waiting":    {ZH: "等待安装开始…", EN: "Waiting to start installation…"},
	"status.installing": {ZH: "正在安装…", EN: "Installing…"},
	"status.all_done":   {ZH: "✔ 全部完成", EN: "✔ All done"},
	"status.some_failed": {ZH: "✘ 完成，%d 个组件失败", EN: "✘ Done, %d component(s) failed"},
	"status.begin":      {ZH: "开始安装 %s", EN: "Installing %s"},
	"status.finish":     {ZH: "%s 完成", EN: "%s finished"},
	"status.tpc_path":   {ZH: "tpc 路径: %s", EN: "tpc path: %s"},
	"status.php_exists":  {ZH: "PHP 已编译安装（%s），跳过重新编译；如需重建请先删除该目录", EN: "PHP already built at %s; skipping rebuild (remove the directory to rebuild)"},
	"status.phpx_exists": {ZH: "libphpx 已编译，跳过重新编译；如需重建请先删除对应库文件", EN: "libphpx already built; skipping rebuild (remove the library to rebuild)"},
	"status.ext_exists":  {ZH: "扩展 %s 已存在，跳过编译；如需重建请先删除该 .so", EN: "Extension %s already exists; skipping build (remove the .so to rebuild)"},
	"status.deps_ready": {ZH: "系统依赖已全部安装", EN: "All system dependencies are installed"},
	"status.tool_ready": {ZH: "编译器工具链已就绪", EN: "Compiler toolchain is ready"},
	"status.refresh_fail": {ZH: "刷新包索引失败，继续尝试安装: %v", EN: "Failed to refresh package index, continuing: %v"},
	"status.cmd":        {ZH: "$ %s", EN: "$ %s"},
	"status.failed":     {ZH: "✘ %v", EN: "✘ %v"},

	"step.system-deps.title": {ZH: "系统依赖库", EN: "System Libraries"},
	"step.system-deps.desc":  {ZH: "通过 apt-get / dnf / yum / brew 安装编译所需的系统头文件与库", EN: "Install system headers and libraries via apt-get / dnf / yum / brew"},
	"step.compiler.title":    {ZH: "编译器工具链", EN: "Compiler Toolchain"},
	"step.compiler.desc":     {ZH: "安装 gcc / g++ / clang / cmake / make / pkg-config", EN: "Install gcc / g++ / clang / cmake / make / pkg-config"},
	"step.libphp.title":      {ZH: "libphp.so", EN: "libphp.so"},
	"step.libphp.desc":       {ZH: "libphp.so：常用扩展与 Swoole 默认静态编译（默认关闭 io_uring，可配置选项）", EN: "libphp.so: common extensions and Swoole statically built in (io_uring off by default, configurable)"},
	"step.libphpx.title":     {ZH: "libphpx.so", EN: "libphpx.so"},
	"step.libphpx.desc":      {ZH: "PHPX C++ 运行库（swoole/phpx cmake 编译）", EN: "PHPX C++ runtime (swoole/phpx cmake build)"},
	"step.php-ext.title":     {ZH: "PHP 扩展", EN: "PHP Extensions"},
	"step.php-ext.desc":      {ZH: "默认扩展静态编入 libphp.so；勾选的附加扩展（php-src / PECL）以 .so 动态载入", EN: "Default extensions are statically built into libphp.so; selected extras (php-src / PECL) load as .so"},
	"step.phpy.title":        {ZH: "phpy (Python 桥接)", EN: "phpy (Python Bridge)"},
	"step.phpy.desc":         {ZH: "独立安装 phpy，依赖 Python Embed 开发库", EN: "Install phpy separately; requires Python Embed headers"},
	"step.tpc.title":         {ZH: "tpc 编译器", EN: "tpc Compiler"},
	"step.tpc.desc":          {ZH: "TypePHP AOT 编译器（由 compiler 源码自举编译）", EN: "TypePHP AOT compiler (self-hosted build from compiler source)"},


	"err.unknown_step":     {ZH: "未知组件: %s", EN: "Unknown component: %s"},
	"err.no_pkg_manager":   {ZH: "未检测到支持的包管理器（apt-get / dnf / yum / brew）", EN: "No supported package manager found (apt-get / dnf / yum / brew)"},
					"err.need_zts":         {ZH: "选项 %s 需要 ZTS PHP，请先在 main 区域启用 ZTS", EN: "Option %s requires ZTS PHP; enable ZTS in the main panel first"},
	"err.need_ext":         {ZH: "选项 %s 需要 PHP 扩展 ext-%s", EN: "Option %s requires PHP extension ext-%s"},
	"err.php_config":       {ZH: "未找到自编译 php-config: %s", EN: "Self-built php-config not found: %s"},
	"err.php_bin":          {ZH: "未找到自编译 PHP 可执行文件: %s", EN: "Self-built PHP executable not found: %s"},
	"err.phpize":           {ZH: "未找到自编译 phpize: %s", EN: "Self-built phpize not found: %s"},
	"err.ini_dir":          {ZH: "无法从 php-config 获取 ini scan 目录", EN: "Cannot get ini scan dir from php-config"},
	"err.tpc_missing":      {ZH: "编译产物中未找到 tpc 可执行文件: %w", EN: "tpc executable not found in build output: %w"},
		"status.fetch_source":  {ZH: "下载源码 %s: %s", EN: "Fetching source %s: %s"},
	"status.fetch_pecl":    {ZH: "下载 PECL 扩展 %s: %s", EN: "Fetching PECL extension %s: %s"},
	"status.retry_download": {ZH: "下载 %s 失败（%v），第 %d/%d 次重试…", EN: "Download %s failed (%v), retry %d/%d…"},
	"status.fetch_composer": {ZH: "下载 Composer: %s", EN: "Fetching Composer: %s"},
	"status.source_cached": {ZH: "使用已缓存源码包 %s", EN: "Using cached source archive %s"},
	"err.unknown_source":   {ZH: "未知源码仓库: %s", EN: "Unknown source repo: %s"},
	"err.fetch_source":     {ZH: "下载源码 %s 失败: %v", EN: "Failed to fetch source %s: %v"},
	"err.extract_source":   {ZH: "解压源码 %s 失败: %v", EN: "Failed to extract source %s: %v"},
	"err.fetch_pecl":       {ZH: "获取 PECL 扩展 %s 失败: %v", EN: "Failed to fetch PECL extension %s: %v"},
	"err.fetch_composer":   {ZH: "下载 Composer 失败: %v", EN: "Failed to fetch Composer: %v"},
	"err.vendor_autoload":  {ZH: "Composer 安装后未找到 vendor/autoload.php", EN: "vendor/autoload.php not found after Composer install"},
	"err.phpx_lib":         {ZH: "未找到 libphpx 库，请先完成 libphpx 组件编译: %s", EN: "libphpx library not found; build the libphpx component first: %s"},
	"status.link_swoole":   {ZH: "链接 Swoole 源码: %s -> %s", EN: "Linking Swoole source: %s -> %s"},
	"status.pecl_empty":    {ZH: "未选择 PECL 动态扩展，跳过", EN: "No PECL extensions selected, skipping"},
	"status.ini_dry":       {ZH: "将写入 php.ini: %s", EN: "Would write php.ini: %s"},
	"panel.swoole":         {ZH: "Swoole 编译选项  [空格]勾选 [Enter/Esc]返回", EN: "Swoole Build Options  [space]toggle [Enter/Esc]back"},
	"panel.ext":            {ZH: "PHP 扩展  [空格]勾选 [Enter/Esc]返回", EN: "PHP Extensions  [space]toggle [Enter/Esc]back"},
	"ext.static_locked":    {ZH: "static（已锁定）", EN: "static (locked)"},
	"footer.select":     {ZH: "Tab 切换 sidebar/main · ↑↓/jk 移动（扩展多列 ←→ 跨列）· 空格/点击 勾选 · Enter 编辑/执行 · l 中/EN · q 退出", EN: "Tab switch sidebar/main · ↑↓/jk move (ext ←→ across cols) · space/click toggle · Enter edit/run · l ZH/EN · q quit"},
	"pkg.installed":       {ZH: "已安装", EN: "installed"},
	"pkg.pending":         {ZH: "待安装", EN: "pending"},
	"err.windows":          {ZH: "Windows 下请直接使用预编译 .dll，tpi 仅支持 Linux 与 macOS", EN: "On Windows use the prebuilt .dll; tpi only supports Linux and macOS"},
	"err.unsupported_os":   {ZH: "不支持的操作系统: %s", EN: "Unsupported operating system: %s"},
	"ok.batch":             {ZH: "[OK] %s", EN: "[OK] %s"},
	"fail.batch":           {ZH: "[FAIL] %s: %v", EN: "[FAIL] %s: %v"},
}

