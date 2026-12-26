# tpi — TypePHP Installer Guide

`tpi` is TypePHP's TUI installer, with source in [`tools/installer`](../../tools/installer). It is written in pure Go (CGO disabled, statically linked) and builds a complete local development environment from source on Linux and macOS: system dependencies, compiler toolchain, PHP / `libphp.so`, `libphpx.so`, optional PHP extensions, `phpy`, and the self-hosted TypePHP compiler `tpc`.

> Windows is not supported by `tpi` (it prints a hint to use prebuilt `.dll` files); on Windows, use the `tpc_v*_windows_x64_*.zip` archives from [GitHub Releases](https://github.com/swoole/typephp/releases).
>
> `tpi` sets up a **local development environment**. It is separate from `php-builder`, the compiler feature that builds a private PHP runtime for a project; see [PHP builder](LIBPHP_INSTALLER.md).

## Getting tpi

### Download from GitHub Release

Choose the asset for your platform in [TypePHP Releases](https://github.com/swoole/typephp/releases). The v0.11.1 release already provides these four binaries.

| Asset | Platform |
|---|---|
| `tpi-linux-x64` | Linux x86-64 |
| `tpi-linux-arm64` | Linux ARM64 |
| `tpi-darwin-x64` | macOS x86-64 |
| `tpi-darwin-arm64` | macOS Apple Silicon |

```bash
# Linux x64 example
curl -fL https://github.com/swoole/typephp/releases/latest/download/tpi-linux-x64 -o tpi
```

Find the original filename (for example, `tpi-linux-x64`) in the matching [release](https://github.com/swoole/typephp/releases). Run `sha256sum tpi` on Linux or `shasum -a 256 tpi` on macOS. Compare the result with the SHA-256 digest of that asset. If the release includes `SHA256SUMS`, you can also use the corresponding entry there. Continue only if the values match.

```bash
chmod +x tpi
./tpi --version
```

### Build from source

Requires Go 1.24.2+ (see `tools/installer/go.mod`):

```bash
cd tools/installer
make -j1 VERSION="$(git describe --tags --always)" build
./tpi --version
go test -p 1 ./...
```

The `Makefile` enforces `CGO_ENABLED=0` and `-p 1`; `VERSION` is embedded in `--version` output and the configuration version field.

## Command-line options

```bash
tpi [options]
```

| Option | Description |
|---|---|
| `--version` | Print version and exit |
| `--dry-run` | Print commands without downloading or installing |
| `--yes` | Non-interactive install of all components (including `phpy`) |
| `--no-sudo` | Do not use `sudo` (requires write access or root) |
| `--job N` | Build parallelism, defaults to CPU count |
| `--lang zh\|en` | UI language; defaults to `TPI_LANG`, then Chinese |
| `--php-version 8.4\|8.5\|8.6` | Target PHP version, default `8.5` |
| `--zts` | Enable ZTS PHP (`--enable-zts`) and Swoole thread support |

Select PHP 8.4 or 8.5 when building `tpc`. The installer also lists 8.6, but it runs `bin/tpc.php` with the selected PHP to build the compiler. The current compiler cannot run on PHP 8.6.

Use both options below to preview commands without opening the interactive UI. With `--dry-run` alone the interactive UI still opens.

```bash
./tpi --yes --dry-run --php-version 8.5 --job 1
```

## Interactive UI

Without `--yes`, `tpi` opens a full-screen Bubble Tea TUI with three areas: **Components**, **Configuration**, and **Actions**.

| Key | Action |
|---|---|
| `j` / `k` or `↑` / `↓` | Move cursor |
| `Tab` | Switch focus between components and configuration |
| `←` / `→` | Move between option controls and extension columns |
| `Space` / `Enter` | Toggle components/extensions; edit an option or run an action in the sidebar |
| `a` / `c` | Select all / clear component checkboxes |
| `l` | Toggle Chinese / English |
| `1` / `2` / `3` | On the confirmation screen: Start Installation / Clean PHP Build / Clean Source Packages |
| `Esc` | Cancel input or go back |
| `G` / `End` | Jump to the latest log during or after installation |
| `q` / `Ctrl+C` | Quit (cancels a running installation) |

Selecting **Start Installation** shows a confirmation screen with a final configuration preview and cleanup actions. If administrator privileges are required, `tpi` prompts for the `sudo` password (never echoed or saved).

## Environment variables and configuration

You can set these variables before starting the installer.

| Variable | Purpose |
| --- | --- |
| `TPI_PREFIX`, `TPI_INSTALL_DIR` | Installation root. The first nonempty value wins. The default is `~/.typephp`. |
| `TPI_PROXY` | Download proxy. Falls back to `HTTPS_PROXY` and then `https_proxy`. |
| `TPI_GITHUB_MIRROR` | URL prefix for source downloads. The mirror must accept the original host and path without the scheme, such as `github.com/owner/repo/…`. |
| `TPI_LANG` | Interface language, `zh` (default) or `en`. An explicit `--lang` takes precedence. |
| `TPI_JOB` | Number of build jobs, as a positive integer. |
| `TPI_PHP_VERSION` | Target PHP version, such as `8.5`. |
| `TPI_PHP_ZTS` | Set to `1`, `true` or `yes` to enable thread safety. |
| `TPI_SWOOLE_ENABLED` | Set to `0` or `false` to disable Swoole. |
| `TPI_SWOOLE_OPTIONS` | Comma- or space-separated Swoole configure flags supported on this platform. |
| `TPI_PHP_EXTENSIONS`, `TPI_PECL_EXTENSIONS` | Optional dynamic extension names, such as `ffi,imagick`. Both set the same list. If both are nonempty, the latter replaces the former. |

The installer selects static extensions based on the PHP version and Swoole options. The extension name list controls dynamic extensions only.

The installer stores settings in `config.json` (mode `0600`) and writes `tpi.log` in the same directory. On Linux this is `$XDG_CONFIG_HOME/tpi/` or `~/.config/tpi/` by default. On macOS it is `~/Library/Application Support/tpi/`.

**Precedence**: a saved `config.json` overrides environment variables and CLI options such as `--job` and `--php-version`; `--yes`, `--dry-run`, `--no-sudo`, and `--lang` always apply, and `--zts` is applied after the saved config. If a CLI option appears to be ignored, inspect or remove `~/.config/tpi/config.json`.

## Components and directory layout

`tpi` runs seven components in a fixed order (selectable individually):

1. **System Libraries** — headers and libraries via `apt-get` / `dnf` / `yum` / `brew`
2. **Compiler Toolchain** — `gcc` / `g++` / `clang` / `cmake` / `make` / `pkg-config`
3. **`libphp.so`** — built from php-src with common static extensions (including `bcmath`, `mbstring`, `curl`, `openssl`, `pdo_mysql`, `pdo_pgsql`, plus `opcache` on PHP 8.5+) and Swoole built in; `io_uring` is off by default, other Swoole options are configurable
4. **`libphpx.so`** — PHPX C++ runtime from `swoole/phpx`
5. **PHP Extensions** — default extensions are static in `libphp.so`; selected extras (php-src / PECL) load as `.so` via `tpi-extensions.ini`
6. **`phpy`** — Python bridge, requires Python Embed headers (`python3-dev` / `Python.h` and `libpython`)
7. **`tpc` compiler** — self-hosted build from `swoole/typephp` source

Layout after installation:

```text
<installDir>/
├── bin/tpc
├── php-<PHPVersion>/                 PHP prefix (configure --prefix)
│   └── etc/php/conf.d/tpi-extensions.ini
└── src/                              source and archive cache
    ├── php-src.tar.gz / php-src/
    ├── phpx.tar.gz / phpx/
    ├── swoole-src.tar.gz / swoole-src/
    ├── phpy.tar.gz / phpy/
    ├── typephp.tar.gz / typephp/
    ├── composer.phar
    └── pecl/<name>/
```

Archives are verified with companion `.sha256` files and cached across runs; failed downloads are retried up to three times.

## Common examples

```bash
# Interactive selection of components and extensions
./tpi

# Non-interactive install of PHP 8.5 with all components
./tpi --yes --php-version 8.5 --job 1

# Enable ZTS and Swoole thread support
./tpi --zts --php-version 8.5

# Custom install directory and proxy
TPI_PREFIX=/opt/typephp TPI_PROXY=socks5h://127.0.0.1:1080 ./tpi --yes

# English UI
./tpi --lang en
```

## Troubleshooting

- **Windows is unsupported**: use the prebuilt release archives instead.
- **Missing `Python.h` / `libpython`**: install `python3-dev` (or the distribution's Python development package) before enabling `phpy`, or leave it unchecked.
- **sudo fails**: ensure the user can run `sudo`, or run as root with `--no-sudo`.
- **Re-download sources**: choose **Clean Source Packages** (`3`) on the confirmation screen, or remove the corresponding archive and `.sha256` under `<installDir>/src`.
- **CLI options appear ignored**: check `config.json`, whose saved values override environment variables and CLI options.
