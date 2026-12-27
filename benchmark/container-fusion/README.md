# Vector filter/map fusion

Run from the TypePHP repository root with a matching PHP-X SDK. Compile with TPC because the workload uses TypePHP generics.

```sh
php bin/tpc.php benchmark/container-fusion/workload.php --job 1 --optimize 2 --output ./container-fusion
./container-fusion
```

On Windows, use `.\container-fusion.exe` for the output and executable path.

All variants share a Vector of 1,048,576 `uint16` values repeating 0 through 65,535. For the two- and five-stage Vector cases, the staged path assigns each intermediate result to a local variable. The fused path chains identical callbacks. The five-stage case narrows to `uint8` before the second filter. Before timing, the program checks both result lengths and compares every element.

Each run discards one warm-up pair, then alternates the order of the two paths over nine pairs of batches. Each batch times 12 calls using `hrtime(true)`, including reading the length and last element. The reported time per call is the median batch average. Input construction and element comparisons are excluded.

## Local results / 本地结果

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Each time below is the median of five independent runs. Speedup is the ratio of the two medians.

| Pipeline / 调用链 | Output / 元素数 | Staged / 分阶段 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: | ---: |
| filter → map | 524,288 | 4.114 ms | 2.533 ms | 1.62× |
| map → filter → map → filter → map | 262,144 | 9.529 ms | 2.187 ms | 4.36× |

For the scalar results, the baseline already fuses `filter → map`. It stores one Vector before calling `reduce()` or `count()`. The chained version consumes each surviving element directly. Before timing, both variants must produce the exact results below. The two tables use separate sets of five runs on the same machine.

| Pipeline / 调用链 | Result / 结果 | Stored Vector / 保存结果 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: | ---: |
| filter → map → reduce | 14,316,470,272 | 2.821 ms | 0.860 ms | 3.28× |
| filter → map → count | 524,288 | 2.325 ms | 0.533 ms | 4.36× |

Inspect the generated `workload.cc`. The two Vector pipelines each call `stdTransformFused` once. Their staged equivalents call `stdTransform` two and five times respectively. Both `fusedSum` and `fusedCount` call `stdReduce` once without a Vector transform. The C++ optimizer can discard unused mapping results when counting. Results vary with compiler, hardware and filter selectivity.

## 复现方法

在 TypePHP 仓库根目录使用匹配的 PHP-X SDK，运行上面的命令。示例使用 TypePHP 泛型，需先用 TPC 编译。Windows 下将输出路径和运行路径改为 `.\container-fusion.exe`。

所有用例共用 1,048,576 个 `uint16` 元素，取值从 0 到 65,535 循环。第一张表的分阶段写法用局部变量保存每一步的结果，融合写法直接串联相同的闭包。五阶段用例在第二次筛选前将元素转为 `uint8`。计时前会校验结果长度并逐项比较。

每次运行先预热一轮，再测九轮，每轮交替两种写法的先后顺序。每批调用 12 次，使用 `hrtime(true)` 计时，包含读取结果长度和末项的时间，不含输入构造和逐项校验。程序输出各批单次平均耗时的中位数。表中每列取五次独立运行的中位数，加速比为两列中位数之比。

第二张表的对照组已经融合 `filter → map`，将生成的 Vector 存入局部变量后再调用 `reduce()` 或 `count()`。直接串联时无需保存这个 Vector。程序在计时前校验两种写法的精确结果。两张表分别在同一台机器上独立运行五次。

可检查生成的 `workload.cc`。第一张表的两条融合链分别只调用一次 `stdTransformFused`，分阶段对照组分别调用两次和五次 `stdTransform`。第二张表的 `fusedSum` 和 `fusedCount` 各调用一次 `stdReduce`，均不创建结果 Vector。计数时，C++ 优化器还可以消除未使用的映射结果。实际收益随编译器、硬件和筛选比例而变。
