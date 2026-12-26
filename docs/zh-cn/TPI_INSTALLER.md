# tpi — TypePHP 安装器使用教程

`tpi` 是 TypePHP 的 TUI 安装器，源码位于 [`tools/installer`](../../tools/installer)。它使用纯 Go 编写（关闭 CGO，静态链接），在 Linux 与 macOS 上从源码一键编译并安装本机开发所需的完整组件：系统依赖、编译器工具链、PHP / `libphp.so`、`libphpx.so`、可选 PHP 扩展、`phpy` 以及 TypePHP 自举编译器 `tpc`。

> Windows 不支持 `tpi`（运行时会提示改用预编译 `.dll`）；Windows 用户请直接使用 [GitHub Release](https://github.com/swoole/typephp/releases) 中的 `tpc_v*_windows_x64_*.zip` 发布包。
>
> `tpi` 用于搭建**本机开发环境**；编译项目时按需构建私有 PHP 运行时的 `php-builder` 是另一套机制，参见 [PHP builder](LIBPHP_INSTALLER.md)。

## 获取 tpi

### 从 GitHub Release 下载

在 [TypePHP Releases](https://github.com/swoole/typephp/releases) 中按平台选择安装器。v0.11.1 已提供下列四个文件。

| 资产名 | 平台 |
|---|---|
| `tpi-linux-x64` | Linux x86-64 |
| `tpi-linux-arm64` | Linux ARM64 |
| `tpi-darwin-x64` | macOS x86-64 |
| `tpi-darwin-arm64` | macOS Apple Silicon |

```bash
# 以 Linux x64 为例
curl -fL https://github.com/swoole/typephp/releases/latest/download/tpi-linux-x64 -o tpi
```

在 [Releases](https://github.com/swoole/typephp/releases) 找到下载版本的原始文件名（如 `tpi-linux-x64`）。Linux 运行 `sha256sum tpi`，macOS 运行 `shasum -a 256 tpi`。将结果与该附件的 SHA-256 摘要比对，发布页提供 `SHA256SUMS` 时也可读取其中对应的记录。只有匹配后才执行以下命令。

```bash
chmod +x tpi
./tpi --version
```

### 从源码构建

需要 Go 1.24.2+（版本见 `tools/installer/go.mod`）：

```bash
cd tools/installer
make -j1 VERSION="$(git describe --tags --always)" build
./tpi --version
go test -p 1 ./...
```

`Makefile` 固定 `CGO_ENABLED=0` 与 `-p 1`，构建产物为当前平台的 `tpi`，构建参数中的 `VERSION` 会写入 `--version` 输出及配置版本字段。

## 命令行参数

```bash
tpi [选项]
```

| 选项 | 说明 |
|---|---|
| `--version` | 打印版本并退出 |
| `--dry-run` | 仅打印将要执行的命令，不实际下载或安装 |
| `--yes` | 非交互模式，按清单安装全部组件（含 `phpy`） |
| `--no-sudo` | 不使用 `sudo`（需自行具备写权限或以 root 运行） |
| `--job N` | 编译并行度，默认取 CPU 核数 |
| `--lang zh\|en` | 界面语言，默认按 `TPI_LANG` 探测，未设置时为中文 |
| `--php-version 8.4\|8.5\|8.6` | 目标 PHP 版本，默认 `8.5` |
| `--zts` | 启用 ZTS PHP（`--enable-zts`），并自动开启 Swoole 线程支持 |

构建 `tpc` 时请选择 PHP 8.4 或 8.5。安装器也列出了 8.6，但它会用所选 PHP 运行 `bin/tpc.php` 来构建编译器，而当前编译器不支持在 PHP 8.6 上运行。

同时使用下面两个选项可直接预览命令。单独使用 `--dry-run` 仍会打开交互界面。

```bash
./tpi --yes --dry-run --php-version 8.5 --job 1
```

## 交互界面

不带 `--yes` 运行时进入 Bubble Tea 全屏 TUI，包含「组件清单」「配置选项」「执行操作」三个区域。

| 按键 | 作用 |
|---|---|
| `j` / `k` 或 `↑` / `↓` | 上下移动光标 |
| `Tab` | 在组件清单与配置选项之间切换焦点 |
| `←` / `→` | 在配置选项与扩展多列之间移动 |
| `Space` / `Enter` | 勾选/取消组件与扩展；在侧栏中编辑选项或执行操作 |
| `a` / `c` | 在配置选项区域全选 / 全不选安装组件 |
| `l` | 中英文界面切换 |
| `1` / `2` / `3` | 在确认页直接选择「开始安装」「清理 PHP 编译」「清理源码包」 |
| `Esc` | 取消当前输入或返回上一步 |
| `G` / `End` | 安装/完成阶段跳到最新日志 |
| `q` / `Ctrl+C` | 退出（安装阶段退出会取消正在执行的任务） |

选择「开始安装」后进入确认页，可预览最终配置或清理已有构建产物；若系统需要管理员权限，会提示输入 `sudo` 密码（密码不回显、不保存）。

## 环境变量与配置文件

启动安装器前可以设置以下变量。

| 变量 | 用途 |
| --- | --- |
| `TPI_PREFIX`、`TPI_INSTALL_DIR` | 安装根目录。按左到右取首个非空值，默认 `~/.typephp`。 |
| `TPI_PROXY` | 下载代理。未设置时依次读取 `HTTPS_PROXY`、`https_proxy`。 |
| `TPI_GITHUB_MIRROR` | 源码下载镜像前缀。镜像须接受去掉协议后的完整路径，例如 `github.com/组织/仓库/…`。 |
| `TPI_LANG` | 界面语言，可选 `zh`（默认）或 `en`。`--lang` 优先。 |
| `TPI_JOB` | 编译任务数，填写正整数。 |
| `TPI_PHP_VERSION` | 目标 PHP 版本，例如 `8.5`。 |
| `TPI_PHP_ZTS` | 设为 `1`、`true` 或 `yes` 启用线程安全模式。 |
| `TPI_SWOOLE_ENABLED` | 设为 `0` 或 `false` 关闭 Swoole。 |
| `TPI_SWOOLE_OPTIONS` | 指定当前平台支持的 Swoole configure 开关，多个开关用逗号或空格分隔。 |
| `TPI_PHP_EXTENSIONS`、`TPI_PECL_EXTENSIONS` | 指定可选动态扩展名，例如 `ffi,imagick`。两者设置同一份列表，同时非空时后者覆盖前者。 |

静态扩展由安装器根据 PHP 版本和 Swoole 选项选择。扩展名列表只控制动态扩展。

安装器将选项写入 `config.json`（权限 `0600`），日志保存在同目录的 `tpi.log` 中。Linux 使用 `$XDG_CONFIG_HOME/tpi/`，默认是 `~/.config/tpi/`。macOS 使用 `~/Library/Application Support/tpi/`。

**配置优先级**：已保存的 `config.json` 会覆盖环境变量和 `--job`、`--php-version` 等命令行选项；`--yes`、`--dry-run`、`--no-sudo`、`--lang` 始终生效，`--zts` 在读取保存配置之后应用。若命令行参数看似未生效，请检查或移除 `~/.config/tpi/config.json`。

## 安装内容与目录布局

`tpi` 按固定顺序执行 7 个组件（可按需勾选）：

1. **系统依赖库**：通过 `apt-get` / `dnf` / `yum` / `brew` 安装编译所需的头文件与库
2. **编译器工具链**：`gcc` / `g++` / `clang` / `cmake` / `make` / `pkg-config`
3. **`libphp.so`**：从 php-src 编译，默认静态编入常用扩展（含 `bcmath`、`mbstring`、`curl`、`openssl`、`pdo_mysql`、`pdo_pgsql` 等，PHP 8.5+ 含 `opcache`）与 Swoole；`io_uring` 默认关闭，其余 Swoole 选项可在界面中调整
4. **`libphpx.so`**：从 `swoole/phpx` 编译 PHPX C++ 运行库
5. **PHP 扩展**：默认扩展静态编入 `libphp.so`；额外勾选的 php-src / PECL 扩展以 `.so` 动态载入，并写入 `tpi-extensions.ini`
6. **`phpy`**：Python 桥接，依赖 Python Embed 开发库（`python3-dev` / `Python.h` 与 `libpython`）
7. **`tpc` 编译器**：从 `swoole/typephp` 源码自举编译

安装后的主要路径：

```text
<installDir>/
├── bin/tpc
├── php-<PHPVersion>/                 PHP 安装前缀（configure --prefix）
│   └── etc/php/conf.d/tpi-extensions.ini
└── src/                              源码与压缩包缓存
    ├── php-src.tar.gz / php-src/
    ├── phpx.tar.gz / phpx/
    ├── swoole-src.tar.gz / swoole-src/
    ├── phpy.tar.gz / phpy/
    ├── typephp.tar.gz / typephp/
    ├── composer.phar
    └── pecl/<name>/
```

源码压缩包附带 `.sha256` 校验文件，重复运行会复用已验证的缓存；下载失败时自动重试 3 次。

## 常用示例

```bash
# 交互式选择组件与扩展
./tpi

# 非交互安装 PHP 8.5 + 全部组件
./tpi --yes --php-version 8.5 --job 1

# 启用 ZTS 与 Swoole 线程支持
./tpi --zts --php-version 8.5

# 自定义安装目录与代理
TPI_PREFIX=/opt/typephp TPI_PROXY=socks5h://127.0.0.1:1080 ./tpi --yes

# 英文界面
./tpi --lang en
```

## 常见问题

- **提示 Windows 不支持**：`tpi` 仅支持 Linux 与 macOS，Windows 请使用预编译发布包。
- **缺少 `Python.h` / `libpython`**：安装 `python3-dev`（或对应发行版的 Python 开发包）后再启用 `phpy`；也可以不勾选该组件。
- **sudo 权限失败**：确认当前用户可执行 `sudo`，或以 root 运行并配合 `--no-sudo`。
- **想重新下载源码**：在确认页选择「清理源码包」（按 `3`），或删除 `<installDir>/src` 中对应归档与 `.sha256`。
- **命令行参数不生效**：检查 `config.json` 中保存的选项是否覆盖了环境变量与命令行参数。
