# GUI 框架文件级裁剪基准

这是一个不依赖图形库的计数器应用。窗口把布局坐标、控件内容和事件写到标准输出，可以逐字节比较不同构建下的行为。输入 `+` 或 `-` 模拟点击两个按钮，`R` 重置计数，其余字符忽略。

[project.yml](project.yml) 始终包含 [app](app/) 和 [framework](framework/) 的全部 22 个 PHP 文件。全局 [main()](app/main.php) 直接或间接使用 Counter、Window、Button、Label、Widget、Column 和 Theme。另有 11 种控件和 3 个辅助类，例如 WebView 依赖 BrowserEngine，Chart 依赖 ChartAxis。可选控件与按钮共享 Widget 基类，便于检查是否因继承关系而误保留所有控件。

## 复测方法

使用支持 `--tree-shaking` 的 TypePHP 编译器及配套 PHPX、PHP SDK。先按仓库资源约定检查可用内存、交换空间、负载及已有构建进程。以下命令用于支持 systemd 用户作用域的 Linux，在仓库根目录执行。运行前确认 1 GiB 不超过可用内存的一半。每次使用空的构建目录，按顺序运行并监测内存及进程数。

```bash
set -eu
unset MAKEFLAGS MFLAGS GNUMAKEFLAGS NINJAFLAGS CFLAGS CXXFLAGS CPPFLAGS LDFLAGS
export PHP_COMPILER_JOBS=1 CMAKE_BUILD_PARALLEL_LEVEL=1 CARGO_BUILD_JOBS=1
lock="${XDG_RUNTIME_DIR:-/tmp}/codex-build-$(id -u).lock"
bench="$PWD/benchmark/gui-tree-shaking"
out=$(mktemp -d)
for mode in full1 pruned1 pruned2 full2; do
    mkdir "$out/$mode"
    flags=()
    if [[ $mode == pruned* ]]; then flags+=(--tree-shaking); fi
    flock -n "$lock" systemd-run --user --scope --quiet -p MemoryMax=1G -p MemorySwapMax=0 \
        /usr/bin/time -f '%e seconds' php bin/tpc.php "$bench/project.yml" \
        --compiler g++ --job 1 -O2 --no-progress --no-color --build-dir "$out/$mode/build" \
        -o "$out/$mode/gui_demo" "${flags[@]}"
    find "$out/$mode/build" -name '*.cc' -type f | wc -l
    stat -c '%n %s bytes' "$out/$mode/gui_demo"
done
php "$bench/verify.php" "$out"/{full1,pruned1,pruned2,full2}/gui_demo
```

[verify.php](verify.php) 使用 [reference.php](reference.php) 运行同一份应用逻辑，检查退出状态、标准错误及完整标准输出。七组输入覆盖默认事件、空串、显式加减、负数、重置、未知字符和 175 个连续事件。

## 一次实测

环境为 WSL2 Ubuntu 24.04 x86-64、PHP 8.5.13 NTS、G++ 13.3.0、`-O2`、`--job 1`。使用同一份编译器源码和已构建的共享库，采用独立空目录，每次重新生成预编译头。按全量、裁剪、裁剪、全量的顺序运行。耗时从启动编译器进程到链接完成并退出，包含裁剪报告生成，不含之后运行程序的时间。未清空操作系统文件缓存。

| 指标 | 默认全量 | 开启裁剪 | 降幅 |
|---|---:|---:|---:|
| 第 1 轮 | 14.707 秒 | 8.579 秒 | |
| 第 2 轮 | 14.432 秒 | 8.571 秒 | |
| 平均构建耗时 | 14.569 秒 | 8.575 秒 | 41.1% |
| 参与预处理的 PHP 文件 | 22 | 8 | 63.6% |
| 生成的 C++ 文件 | 22 | 8 | 63.6% |
| 链接的目标文件 | 26 | 12 | 53.8% |
| 可执行文件大小 | 238,928 字节 | 118,024 字节 | 50.6% |

两次裁剪分析分别耗时 27.33 和 26.04 毫秒，均未回退。生成文件数包含模块入口 `extension-gui_demo.cc`。Theme 只声明常量，不单独生成翻译单元。两组都额外编译了 4 个 PHPX 运行时源文件。产物为未做 strip 的动态链接 ELF，大小不含共享库。

4 个可执行文件的 28 次输出对照全部通过。同种模式的两次构建所得可执行文件 SHA-256 相同。结果只代表该模拟项目，实际收益取决于组件拆分、依赖关系和原生构建成本。
