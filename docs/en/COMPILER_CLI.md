# TypePHP Compiler Command Line

## Bash Autocompletion

TypePHP provides Bash completion that is kept in sync with the current compiler arguments. To enable it temporarily in the current terminal:

```shell
source <(./tpc --generate-completion=bash)
```

When developing from the source repository, you can also run `source tools/completions/tpc.bash` directly.

To install it for the current user and have it auto-loaded in subsequent Bash sessions:

```shell
mkdir -p "$HOME/.local/share/bash-completion/completions"
./tpc --generate-completion=bash \
    > "$HOME/.local/share/bash-completion/completions/tpc"
```

If your system does not automatically scan the user completion directory, you can load it in `~/.bashrc`:

```shell
source "$HOME/.local/share/bash-completion/completions/tpc"
```

For a system-wide installation, write the generated output to `/usr/share/bash-completion/completions/tpc`. This operation typically
requires root privileges.

The completion supports build options, WASM profiles, build modes, PHP/C++ versions, sanitizers, input sources,
project YAML, Python source files, and directory arguments. Everything after `--` is treated as arguments of the compiled program itself, and the completer
does not interpret them as `tpc` arguments anymore.

Release packages ship a pre-generated `tools/completions/tpc.bash`. This file is produced by the same generator, with unit
tests ensuring it matches the output of `./tpc --generate-completion=bash`.

This document is kept in sync with `src/Translator.php::showUsage()`. Usage:

```bash
bin/tpc.php <file|dir|project.yml> [options] [-- program-args...]
```

## Common Examples

```bash
# Compile a single file
bin/tpc.php app.php

# Optimize and run; arguments after `--` are passed to the generated program
bin/tpc.php app.php -O2 -r -- --flag value

# Compile a project configuration
bin/tpc.php project.yml -O2 -j 8

# Generate a PHP extension
bin/tpc.php extension/ -m ext -o my_extension

# Only generate C++, without compiling and linking
bin/tpc.php app.php --dry --build-dir /tmp/typephp-build
```

## Build Options

| Option | Description |
|---|---|
| `-O <0-3>` | Optimization level, default `0`. |
| `-d`, `--debug` | Debug build; disables optimization and adds debug symbols and TypePHP source tracking. |
| `-o`, `--output <file>` | Output file name. |
| `-m`, `--mode <bin|lib|ext>` | Build mode, default `bin`. |
| `--sapi <embed|cli|fpm>` | SAPI used by a `bin` target; accepts a comma-separated list. Default: `embed`. |
| `--entry <file>` | PHP entry file executed by the CLI SAPI; the CLI value overrides YAML `entry`. |
| `--php-builder[=<config>]` | Build PHP from php-src; omitted config defaults to `{}`, for example `--php-builder='extensions: [swoole, mongodb]; zts: on'`. |
| `-r`, `--run` | Run after a successful build. |
| `-j`, `--job <num>` | Number of parallel compilation jobs, default `4`. |
| `-f`, `--force` | Ignore the phpx misc object cache and force recompilation. |
| `--build-dir <dir>` | Directory for generated C++ and intermediate artifacts. |
| `--dry` | Only generate C++, skipping compilation and linking. |
| `--tree-shaking` | Prune unreachable PHP files starting at global `main()`. Off by default. Only supported for a regular `bin` target with the embed SAPI alone. |
| `--format` | Run clang-format on the generated code. |
| `--no-progress` | Do not show the progress bar; output progress per file. |
| `--no-color` | Disable colored output. |
| `--proxy <url>` | Use an HTTP(S) or SOCKS proxy for network transfers. |

`-v` / `--version` only displays the version; it is not a verbose option.

`mode` describes the artifact type, while `sapi` describes the PHP process
interface. `cli` and `fpm` are not build modes. They require `php-builder`;
`embed` can use either the host `libphp` (the default) or a private static PHP
runtime. When the default Embed build cannot find the host library, an
interactive invocation offers to enable `php-builder`. In CI, pass the option
explicitly.

The equivalent YAML is:

```yaml
mode: bin
sapi: [cli, fpm, embed]
php-builder:
  extensions: [swoole, mongodb]
  zts: on
```

`php-builder` does not depend on the host PHP runtime or modify the downloaded
php-src tree. It collects extension requirements from project sources, YAML,
and Composer metadata, then configures a private static runtime using libraries
provided by the operating system.

`php-builder.zts` and `php-builder.debug` accept `on` / `off` and default to
the host's `PHP_ZTS` / `PHP_DEBUG` when omitted. The target and compiler must
match in PHP major/minor, ZTS, and DEBUG; mismatches fail the build. A different
release (patch) version only warns. See [PHP builder](LIBPHP_INSTALLER.md).

### File-level tree shaking

Run `bin/tpc.php project.yml --tree-shaking --dry --job 1` to inspect the list of generated C++ files. Remove `--dry` to compile and link. Only an explicit `--tree-shaking` enables the following optional settings.

```yaml
tree-shaking:
  scope: [./framework]
  keep: [./framework/Events/Callbacks.php]
  report: true
```

`scope` limits pruning to the listed paths. By default, all ordinary PHP source files are eligible. Files outside the scope and paths in `keep` retain their dependencies. Paths are relative to the project file. These rules cannot restore files excluded by `ignore`. Analysis considers every method in each file. Unresolved dynamic calls or external native entry points can trigger a full build.

Pruned builds use `<build-dir>/.typephp-tree-shaking/<target>/`. Enable `report` to inspect retained and removed paths and fallback reasons in `reports/reachability.json` under that directory. See [file-level tree shaking](https://github.com/swoole/typephp-docs/blob/master/en/tree-shaking.md).

## Target and Toolchain

| Option | Description |
|---|---|
| `--php-version <8.4|8.5>` | Restrict the accepted PHP syntax version and select the php-builder PHP branch; default `8.5`. |
| `--cxx-std <ver>` | C++ standard, e.g. `c++17`, `c++20`. |
| `--march <arch>` | Target instruction set, e.g. `native`, `x86-64-v3`. |
| `--target-platform <triple>` | Cross-compilation target triple. |
| `--lto` | Enable Link Time Optimization. |
| `--sanitize <type>` | Enable a sanitizer, e.g. `address`, `undefined`. |
| `--no-console` | Windows GUI mode hides the console window. |
| `--profile` | Enable the gperftools profiler on Linux and force recompilation of related objects. |

`--php-version` controls the source syntax accepted by the parser and is also used in `project.yml` to select source files based on `PHP_VERSION` / `PHP_VERSION_ID`. It is not responsible for choosing the PHP installation directory to link against.

The minimum runtime version for both TypePHP and PHPX is PHP 8.4. Without php-builder, `--php-version` and the actually linked `libphp.so` do not need to match exactly in minor version, but both must be PHP 8.4 or higher. With php-builder, the selected PHP branch must match the major/minor version of the PHP running the compiler.

### Building with clang-cl on Windows

Windows uses MSVC by default. To build with LLVM, open an x64 Visual Studio developer
shell, make sure `clang-cl.exe` is on `PATH`, and run `tpc project.yml --compiler clang-cl`.
You can also select the compiler in `project.yml`.

```yaml
cpp-compiler: clang-cl
cxx-std: c++20
```

TypePHP uses the MSVC ABI, the dynamic CRT (`/MD`), and Microsoft's `link.exe`.
Keep the Visual Studio Build Tools and Windows SDK installed. You can use the same
PHP and PHPX libraries as an MSVC build. External C and C++ sources use Clang
dependency files for incremental builds.

- C++17 is the default. C++20, C++23 (`c++2b`) and C++26 (`c++2c`) require a
  driver that supports the selected revision. `c++latest` follows the installed driver.
- `--lto` and `lto: true` are unsupported with this backend. Use `cl` for MSVC LTO.
- TypePHP passes custom flags through unchanged. Keep each YAML list item at
  the same indentation. A stray `-` tells clang-cl to read from standard input.

## C++ Compilation and Link Arguments

These arguments can all be repeated:

```bash
-I /opt/library/include
-D FEATURE_ENABLED=1
-L /opt/library/lib
-l curl
```

Corresponding long options:

- `--include-path`
- `--define`
- `--link-path`
- `--link-lib`

## Project Configuration Precedence

When a `project.yml` is passed, command-line arguments take precedence over same-named settings in the YAML. For the project file format, see the user documentation and the project configuration parser in the code.

### Symlinked source directories

Scanning a source directory descends into symlinked directories, so a dependency
installed by a Composer path repository -- which is installed as a symlink -- is
compiled like any other source. A link pointing at one of its own ancestors does
not recurse, and a file reached through more than one link is compiled once.

Excluding one is the ordinary `ignore` entry, written as the path that reaches
it rather than the path it points at:

```yaml
ignore:
  - vendor/vendor/mylib
```

### Precompiled object files

A project can add object files produced by an external native toolchain as
generic link inputs:

```yaml
objects:
  - build/startup.o
  - path: build/platform.obj
    if: PHP_OS_FAMILY == "Windows"
```

Paths are resolved relative to `project.yml` and accept the same conditions as
`sources`. `tpc` only loads and links `.o`/`.obj` files; it does not recompile
their C, C++, or assembly sources. Native sources using the project's common
options should remain in `sources`; `objects` is intended for separately built
translation units that remain ABI-compatible with the final target. Objects
built with `-m32` cannot be linked into a 64-bit target and need a separate
project-owned packaging step after tpc emits its ELF.
Use `cxx-flags`, `c-flags`, `asm-flags`, and `ld-flags` for project-wide C++,
C, assembler, and linker options.

### Extension metadata

An extension project can declare metadata in `project.yml`:

```yaml
name: my_extension
mode: ext
version: 1.0.0
info:
  Author: Example Team
  Description: Example native extension
  License: Apache-2.0
```

`version` is exposed through the Zend module entry, including
`ReflectionExtension::getVersion()`. The `info` mapping accepts arbitrary row
labels and scalar values. TypePHP preserves their order in the module's
dedicated `phpinfo()` section.

### PHP Extension Dependencies

When a program depends on other PHP extensions, the required modules can be written into the Zend module dependency table:

```yaml
extension-dependencies:
  - pdo_mysql
  - curl
```

`ext-deps` is an equivalent shorthand name. Only one of these names can be used in a project; using both `extension-dependencies` and `ext-deps` produces a configuration error.

The compiler generates a `ZEND_MOD_REQUIRED` for each entry. Zend checks whether these extensions are loaded when loading the TypePHP module. This setting does not represent native link libraries; C/C++ link dependencies still use `link-libs`.

### Embedded PHP dependencies and resources

A release `mode: bin` project can package Composer vendor files, PHP fallback
files, and read-only resources through `embedded-files`:

```yaml
embedded-files:
  - vendor
  - resources
```

The build needs matching PHP CLI and OPcache installations. The runtime does
not need PHP CLI, OPcache, Composer installation, or a disk vendor tree. See
[Embedding PHP Dependencies in an Executable](EMBEDDED_FILES.md) for the full
workflow and limitations.

## Windows application manifest

Use the top-level `manifest` key alongside `resource` for a Windows application manifest. The compiler resolves relative paths from the project directory, checks that the file exists and embeds it as an `RT_MANIFEST` resource in the executable. The icon is optional.

```yaml
manifest: assets/app.manifest
resource:
  icon: assets/app.ico
```

## Native projects with project.xml

To build a Nano program from PHP, C and C++ sources, pass `project.xml` directly to the compiler. The PHP process running the compiler requires `ext-dom`. PHP sources follow the Nano runtime restrictions.

For example, place an entry point in `main.php` and helper functions in `helper.c` alongside this `project.xml`.

```xml
<project mode="native" name="demo">
  <target>native</target>
  <build-type>release</build-type>
  <sources>
    <source>main.php</source>
    <source>helper.c</source>
  </sources>
  <output>demo</output>
</project>
```

```shell
php vendor/bin/tpc.php project.xml --build-dir build/demo --run
```

- The root must be `<project mode="native">`. Provide at least one existing `<source>` relative to the XML file. Accepted extensions are `.php`, `.c`, `.cc`, `.cpp` and `.cxx`. Omit the `helper.c` line for a PHP-only project.
- Set `target` to `native` (default) or `wasip2` and `build-type` to `release` (default) or `debug`. The `compiler` and `c-compiler` elements select the C++ and C compilers respectively.
- The default `build-dir` is `build/native-<target>`. Relative `output` paths start in the build directory. The example produces `build/demo/demo`.
- Put the XML path first. This entry point accepts one project file and supports `--build-dir`, `--proxy` and `--run` (`-r`). Running a `wasip2` artifact requires Wasmtime. Other options for YAML builds are rejected.

## Viewing the Authoritative Help

The command-line implementation may continue to evolve; for released versions the actual arguments are determined by the following command:

```bash
bin/tpc.php --help
```

For compatibility boundaries, see [INCOMPATIBLE_PHP_FEATURES.md](INCOMPATIBLE_PHP_FEATURES.md); for build modes, see [COMPILATION_MODES.md](COMPILATION_MODES.md).
