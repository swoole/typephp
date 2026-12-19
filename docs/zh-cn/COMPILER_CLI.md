# TypePHP 编译器命令行

## Bash 自动补全

TypePHP 提供与当前编译器参数同步的 Bash completion。当前终端临时启用：

```shell
source <(./tpc --generate-completion=bash)
```

从源码仓库开发时也可以直接执行 `source completions/tpc.bash`。

安装到当前用户并在后续 Bash 会话自动加载：

```shell
mkdir -p "$HOME/.local/share/bash-completion/completions"
./tpc --generate-completion=bash \
    > "$HOME/.local/share/bash-completion/completions/tpc"
```

如果系统没有自动扫描用户 completion 目录，可在 `~/.bashrc` 中加载：

```shell
source "$HOME/.local/share/bash-completion/completions/tpc"
```

系统级安装可将生成结果写入 `/usr/share/bash-completion/completions/tpc`。该操作通常
需要 root 权限。

补全支持编译选项、WASM profile、构建模式、PHP/C++ 版本、sanitizer、输入源码、
项目 YAML、Python 源文件以及目录参数。`--` 之后是被编译程序自身的参数，补全器
不会再把它们解释为 `tpc` 参数。

发布包携带预生成的 `completions/tpc.bash`。此文件由同一个生成器产生，并有单元
测试保证它与 `./tpc --generate-completion=bash` 的输出一致。

本文档与 `src/Translator.php::showUsage()` 保持同步。使用：

```bash
bin/tpc.php <file|dir|project.yml> [options] [-- program-args...]
```

## 常用示例

```bash
# 编译单文件
bin/tpc.php app.php

# 优化并运行，`--` 后参数传给生成的程序
bin/tpc.php app.php -O2 -r -- --flag value

# 编译项目配置
bin/tpc.php project.yml -O2 -j 8

# 生成 PHP 扩展
bin/tpc.php extension/ -m ext -o my_extension

# 只生成 C++，不编译和链接
bin/tpc.php app.php --dry --build-dir /tmp/typephp-build
```

## 构建选项

| 选项 | 说明 |
|---|---|
| `-O <0-3>` | 优化级别，默认 `0`。 |
| `-d`, `--debug` | 调试构建；关闭优化、增加调试符号和 TypePHP 源码跟踪。 |
| `-o`, `--output <file>` | 输出文件名。 |
| `-m`, `--mode <bin|lib|ext>` | 构建模式，默认 `bin`。 |
| `--sapi <embed|cli|fpm>` | `bin` 目标使用的 SAPI，支持逗号分隔的多个值；默认 `embed`。 |
| `--entry <file>` | CLI SAPI 启动时执行的 PHP 入口文件；命令行配置覆盖 YAML 的 `entry`。 |
| `--php-builder[=<配置>]` | 从 php-src 构建 PHP；省略配置时默认为 `{}`，例如 `--php-builder='extensions: [swoole, mongodb]; zts: on'`。 |
| `-r`, `--run` | 构建成功后运行。 |
| `-j`, `--job <num>` | 并行编译任务数，默认 `4`。 |
| `-f`, `--force` | 忽略 phpx misc 对象缓存，强制重新编译。 |
| `--build-dir <dir>` | 生成的 C++ 和中间产物目录。 |
| `--dry` | 只生成 C++，跳过编译与链接。 |
| `--format` | 对生成代码运行 clang-format。 |
| `--no-progress` | 不显示进度条，逐文件输出进度。 |
| `--no-color` | 禁用彩色输出。 |
| `--proxy <url>` | 所有网络传输使用 HTTP(S) 或 SOCKS 代理。 |

`-v` / `--version` 只显示版本，不是 verbose 选项。

`mode` 表达产物类型，`sapi` 表达 PHP 进程接口；`cli` 和 `fpm` 不是构建模式。
两者都强依赖 `php-builder`。`embed` 既可使用默认的宿主机 `libphp`，也可使用
私有的静态 PHP 运行时。当默认 Embed 构建找不到宿主库时，交互式运行会询问是否启用
`php-builder`；CI 中应显式传入该选项。

等价的 YAML 配置为：

```yaml
mode: bin
sapi: [cli, fpm, embed]
php-builder:
  extensions: [swoole, mongodb]
  zts: on
```

`php-builder` 不依赖宿主机 PHP 运行时，也不会修改下载的 php-src 原始目录。它会从
项目源码、YAML 和 Composer 元数据收集扩展依赖，自动生成 configure 参数，并使用
操作系统提供的底层库构建私有静态运行时。

`php-builder.zts` 和 `php-builder.debug` 接受 `on` / `off`，省略时分别默认采用
宿主的 `PHP_ZTS` / `PHP_DEBUG`。目标与编译器的 PHP major/minor、ZTS、DEBUG
必须一致，否则报错；release（补丁）版本不同只警告。详见 [PHP builder](LIBPHP_INSTALLER.md)。

## 目标和工具链

| 选项 | 说明 |
|---|---|
| `--php-version <8.4|8.5>` | 限制接受的 PHP 语法版本，也选择 php-builder 的 PHP 分支；默认 `8.5`。 |
| `--cxx-std <ver>` | C++ 标准，例如 `c++17`、`c++20`。 |
| `--march <arch>` | 目标指令集，例如 `native`、`x86-64-v3`。 |
| `--target-platform <triple>` | 交叉编译目标 triple。 |
| `--lto` | 启用 Link Time Optimization。 |
| `--sanitize <type>` | 启用 sanitizer，例如 `address`、`undefined`。 |
| `--no-console` | Windows GUI 模式隐藏控制台窗口。 |
| `--profile` | Linux 上启用 gperftools profiler，并强制重编译相关对象。 |

`--php-version` 控制解析器接受的源码语法，也用于 `project.yml` 中依据 `PHP_VERSION` / `PHP_VERSION_ID` 选择源文件。它不负责选择链接的 PHP 安装目录。

TypePHP 和 PHPX 的最低运行时版本均为 PHP 8.4。未启用 php-builder 时，`--php-version` 与实际链接的 `libphp.so` 不要求小版本完全相同，但两者都必须为 PHP 8.4 或更高版本。启用 php-builder 时，所选 PHP 分支必须与运行编译器的 PHP major/minor 一致。

### Windows：MSVC 与 clang-cl 后端

Windows 上 `--compiler cl`（默认）使用 MSVC 后端。通过 `--compiler` 或 `project.yml` 的
`cpp-compiler` 选择 `clang-cl`，或选择可执行文件名为 `clang-cl.exe` 的命令时，使用
clang-cl 后端：

```yaml
cpp-compiler: clang-cl
cxx-std: c++23preview
```

clang-cl 后端使用 MSVC 命令行方言与 Microsoft ABI：编译命令为 `/c /nologo /Fo /I /D /FI
/bigobj /utf-8 /O2 /MD /EHsc /std:...`，链接仍使用 MSVC `link.exe` 与生成的响应文件。
因此 clang-cl 生成的目标文件可以与预建的 MSVC 库以及 `cl.exe` 生成的目标文件一起链接。

与 `cl` 后端的差异：

- **不支持 LTO。** `--lto` / `lto: true` 会直接报错，而不是传入 `/GL`（clang-cl 忽略）
  或 `/LTCG`（`link.exe` 不接受 clang-cl 输出）。请关闭 LTO，或继续使用 `cl` 后端。
- 不发射 `/GL`、`/LTCG`、`/Gy`、`/Gw`、`/Zc:inline`、`/Zc:preprocessor`、`/Fd` 和
  `/FS`。调试构建使用 `/Od /Zi`，CodeView 信息保留在各目标文件中。若你在 `cxx-flags`
  中自行写入 `/Zc:preprocessor`，该参数会保留，只产生 unused-argument 警告。
- `--cxx-std` 接受与 GCC/Clang 后端相同的名称，并映射为 clang-cl 的 `/std:` 值：
  `c++23`、`c++2b`、`c++2c` 映射为 `c++23preview`；`c++26`、`c++2d`、`c++latest` 映射为
  `c++latest`；`gnu++*` 映射为对应的 `c++*` 值。
- `--march` 以 `-march=<arch>` 传给 clang-cl（例如 `-march=native`）。
- C 源文件使用 `/TC`；`c11`、`c17`、`c23`/`c2x` 分别映射为 `/std:c11`、`/std:c17`、
  `/std:clatest`。

前提：可用的 Visual Studio / Build Tools 开发人员环境（使 `link.exe`、`rc.exe` 以及 MSVC
头文件、库、标准库可用），以及提供 `clang-cl.exe` 的 LLVM 安装。C 运行库选择须保持一致
（后端会发射 `/MD`）。clang-cl 22.1.8 接受 `/std:c++23preview`；更旧的驱动可能拒绝该选项。

所有后端都会丢弃用户 flags（`cxx-flags`、`c-flags`、`ld-flags`、`asm-flags`）中孤立的
`-` token。裸 `-` 不是合法编译选项：`cl.exe` 恰好容忍它，但 clang-cl 会把它当作标准输入
（`use /Tc or /Tp to set input type for standard input`），GCC/Clang 则把它当作不存在的输入
文件。YAML 列表项缩进错误时就会产生这种 token：`- /MD` 后跟缩进更深的 `- /DNOMINMAX` 会被
解析为单个标量 `/MD - /DNOMINMAX`，生成的 argv 因而在两个选项之间出现一个孤立的 `-`。
如果你的项目遇到此问题，请同时修正 `project.yml` 的列表缩进。

## C++ 编译和链接参数

这些参数均可重复：

```bash
-I /opt/library/include
-D FEATURE_ENABLED=1
-L /opt/library/lib
-l curl
```

对应长选项：

- `--include-path`
- `--define`
- `--link-path`
- `--link-lib`

## 项目配置优先级

传入 `project.yml` 时，命令行参数优先于 YAML 中的同名配置。项目文件格式参见用户文档及代码中的项目配置解析器。

### 符号链接的源码目录

扫描源码目录时会进入符号链接指向的目录，因此通过 Composer path 仓库安装的依赖
（以符号链接方式安装）会像其他源码一样被编译。指向自身上级目录的链接不会无限
递归；通过多个链接都能访问到的文件只会被编译一次。

如需排除，使用常规的 `ignore` 配置，并按访问该目录所用的路径书写，而不是链接
指向的目标路径：

```yaml
ignore:
  - vendor/vendor/mylib
```

### 预编译对象文件

项目可以把外部工具链生成的对象文件作为通用链接输入：

```yaml
objects:
  - build/startup.o
  - path: build/platform.obj
    if: PHP_OS_FAMILY == "Windows"
```

路径相对于 `project.yml` 解析，并支持与 `sources` 相同的条件表达式。
`tpc` 只负责装载并链接 `.o`/`.obj`，不会重新编译其对应的 C、C++ 或汇编源码。
使用项目通用编译参数的原生源码应继续放在 `sources`；`objects` 主要用于单独编译
且与最终目标 ABI 兼容的编译单元。`-m32` 对象不能直接链接到 64 位目标，需要在
tpc 产出 ELF 后由项目自己的构建流程另行封装。
使用 `cxx-flags`、`c-flags`、`asm-flags` 和 `ld-flags` 分别设置项目级
C++、C、汇编和链接参数。

### 扩展元数据

扩展项目可以在 `project.yml` 中声明元数据：

```yaml
name: my_extension
mode: ext
version: 1.0.0
info:
  Author: Example Team
  Description: Example native extension
  License: Apache-2.0
```

`version` 会写入 Zend 模块入口，并可通过 `ReflectionExtension::getVersion()` 获取。
`info` 映射接受任意行标签和标量值，TypePHP 会保持配置顺序，并将它们显示在模块独立的
`phpinfo()` 区块中。

### PHP 扩展依赖

程序依赖其他 PHP 扩展时，可以将必需模块写入 Zend 模块依赖表：

```yaml
extension-dependencies:
  - pdo_mysql
  - curl
```

`ext-deps` 是等价的简写名称。一个项目中只能使用其中一个配置名；同时出现 `extension-dependencies` 和 `ext-deps` 会产生配置错误。

编译器会为每一项生成 `ZEND_MOD_REQUIRED`。Zend 在加载 TypePHP 模块时检查这些扩展是否已加载。该配置不表示原生链接库；C/C++ 链接依赖仍使用 `link-libs`。

使用 `async`、`await`、`std::chan()`、`std::latch()` 或 `std::socket()` 的[异步程序](ASYNC.md)仅支持 Embed SAPI 的 `bin` 模式。编译器自动为目标程序添加 `swoole` 依赖，无需重复配置。编译器本身无需加载 Swoole，目标环境必须在启动前加载该扩展。

### 内嵌 PHP 依赖和资源

发布用的 `mode: bin` 项目可以通过 `embedded-files` 将 Composer vendor、PHP
fallback 文件和只读资源打包进可执行文件：

```yaml
embedded-files:
  - vendor
  - resources
```

构建时需要匹配的 PHP CLI 和 OPcache；运行时不需要 PHP CLI、OPcache、Composer
安装或磁盘 vendor。完整用法和限制见
[将 PHP 依赖嵌入可执行文件](EMBEDDED_FILES.md)。

## 查看权威帮助

命令行实现可能继续演进，发布版本的实际参数以以下命令为准：

```bash
bin/tpc.php --help
```

兼容性边界参见 [INCOMPATIBLE_PHP_FEATURES.md](INCOMPATIBLE_PHP_FEATURES.md)，构建模式参见 [COMPILATION_MODES.md](COMPILATION_MODES.md)。
