# Std container algorithm fusion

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

For the scalar results, the baseline already fuses `filter → map`. It stores one Vector before calling `reduce()` or `count()`. The chained version consumes each surviving element directly. Before timing, both variants must produce the exact results below. Each table uses a separate set of five runs on the same machine.

| Pipeline / 调用链 | Result / 结果 | Stored Vector / 保存结果 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: | ---: |
| filter → map → reduce | 14,316,470,272 | 2.821 ms | 0.860 ms | 3.28× |
| filter → map → count | 524,288 | 2.325 ms | 0.533 ms | 4.36× |

The search benchmark compares `indexOf()` on a stored Vector with the same query fused into `filter → map`. The input repeats every 65,536 elements. Searching for `32762` matches at zero-based index 32,766 after reading 32,767 source elements (about 3.1%). Searching for `32768` requires scanning all 1,048,576 elements. Both paths verify the expected indices before timing.

| Query / 查询 | Index / 下标 | Stored Vector / 保存结果 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: | ---: |
| `indexOf(32762)` | 32,766 | 2.454 ms | 0.029 ms | ≈85× |
| `indexOf(32768)` | -1 | 2.660 ms | 0.842 ms | 3.16× |

Ratios use the displayed medians rounded to 0.001 ms. The early hit benefits from skipping most of the input. The miss measures a full scan without allocating a result Vector.

Inspect the generated `workload.cc`. The two Vector pipelines each call `stdTransformFused` once. Their staged equivalents call `stdTransform` two and five times respectively. Both `fusedSum` and `fusedCount` call `stdReduce` once without a Vector transform. `fusedIndex` calls `stdIndexOfFused` once. The C++ optimizer can discard unused mapping results when counting. Results vary with compiler, hardware and filter selectivity.

## 复现方法

在 TypePHP 仓库根目录使用匹配的 PHP-X SDK，运行上面的命令。示例使用 TypePHP 泛型，需先用 TPC 编译。Windows 下将输出路径和运行路径改为 `.\container-fusion.exe`。

所有用例共用 1,048,576 个 `uint16` 元素，取值从 0 到 65,535 循环。第一张表的分阶段写法用局部变量保存每一步的结果，融合写法直接串联相同的闭包。五阶段用例在第二次筛选前将元素转为 `uint8`。计时前会校验结果长度并逐项比较。

每次运行先预热一轮，再测九轮，每轮交替两种写法的先后顺序。每批调用 12 次，使用 `hrtime(true)` 计时，包含读取结果长度和末项的时间，不含输入构造和逐项校验。程序输出各批单次平均耗时的中位数。表中每列取五次独立运行的中位数，加速比为两列中位数之比。

第二张表的对照组已经融合 `filter → map`，将生成的 Vector 存入局部变量后再调用 `reduce()` 或 `count()`。直接串联时无需保存这个 Vector。程序在计时前校验两种写法的精确结果。每张表均在同一台机器上独立运行五次。

第三张表比较保存 `filter → map` 的结果后查找与直接串联 `indexOf()` 的耗时。输入每 65,536 个元素重复一次。查找 `32762` 时，读取 32,767 个输入元素（约 3.1%）就会命中，结果下标为 32,766。查找 `32768` 时，需要扫描全部 1,048,576 个元素，结果为 `-1`。计时前会校验两种写法返回的下标。加速比按表中保留三位小数的耗时中位数计算。提前命中的收益与命中位置密切相关，未命中的结果反映了完整扫描时省去结果 Vector 的收益。

可检查生成的 `workload.cc`。第一张表的两条融合链分别只调用一次 `stdTransformFused`，分阶段对照组分别调用两次和五次 `stdTransform`。第二张表的 `fusedSum` 和 `fusedCount` 各调用一次 `stdReduce`，均不创建结果 Vector。第三张表的 `fusedIndex` 只调用一次 `stdIndexOfFused`。计数时，C++ 优化器还可以消除未使用的映射结果。实际收益随编译器、硬件和筛选比例而变。

## Map and OrderedMap / 映射容器

```sh
php bin/tpc.php benchmark/container-fusion/map-workload.php --job 1 --optimize 2 --output ./map-fusion
./map-fusion
```

On Windows use `.\map-fusion.exe`. The workload inserts 65,536 `uint16` key-value pairs with keys and values ranging from 0 to 65,535. Input construction is outside the timed region. Each case alternates the two paths over one warm-up pair and nine measured pairs of five calls per path. Each batch checks its total. The times below are medians of the per-run median times over five independent runs on the machine above.

| Pipeline / 调用链 | Staged / 分阶段 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Map `values → reduce` | 0.247 ms | 0.142 ms | 1.74× |
| Map `values → filter → map → reduce` | 0.513 ms | 0.444 ms | 1.16× |
| OrderedMap `filter → map → reduce` | 18.156 ms | 0.750 ms | 24.21× |

The first row sums all values (2,147,450,880). The other two keep the lower half, multiply each value by three, narrow to `uint16` and sum the results (894,779,392). Both Map baselines save a Vector from `values()`. The second baseline already fuses its subsequent Vector operations. The OrderedMap baseline constructs two intermediate trees, each with 32,768 entries. Removing those allocations accounts for a much larger gain. Hash layout, selectivity and hardware affect the measured speedup.

Windows 下将输出和运行路径改为 `.\map-fusion.exe`。程序插入 65,536 个 `uint16` 键值对，键和值均为 0 到 65,535。计时不含输入构造。预热一轮后交替测量九轮，每批调用五次并校验总和。表中耗时为同一台机器上五次独立运行所得中位数的中位数。

第一行对全部元素求和，结果为 2,147,450,880。其余两行保留较小的一半，逐项乘以三并转为 `uint16` 后求和，结果为 894,779,392。两组 Map 对照都保存了 `values()` 返回的 Vector，第二组后续的 Vector 操作已融合。OrderedMap 对照会创建两棵各有 32,768 个节点的中间树，省掉这些分配带来的收益更大。哈希表布局、筛选比例和硬件都会影响实测结果。

## Native objects / 原生对象

```sh
php bin/tpc.php benchmark/container-fusion/native-workload.php --job 1 --optimize 2 --output ./native-fusion
./native-fusion
```

Use `.\native-fusion.exe` on Windows. Both paths read the same 131,072 distinct Native objects. The `uint16` field `id` ranges from 0 to 65,535 twice. Construction is outside the timed region. The staged path saves the filtered object Vector and, for the sum, a second Vector of mapped `uint16` values. The fused path reads the fields directly while keeping the source container rooted for the traversal.

| Pipeline / 调用链 | Staged / 分阶段 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `filter → count` | 2.196 ms | 0.511 ms | 4.30× |
| `filter → map → reduce` | 3.357 ms | 0.667 ms | 5.03× |

The filter keeps 65,536 objects with `id < 32768`. The map multiplies each ID by three and narrows to `uint16` before the addition, yielding 1,789,558,784. Every batch checks its total. The same machine and timing protocol as the map benchmark were used, with five calls per batch, one warm-up pair, nine measured pairs in alternating order and five independent runs. Speedups are ratios of the median times and depend on object layout and selectivity.

Windows 下将输出和运行路径改为 `.\native-fusion.exe`。两种写法共用 131,072 个不同的原生对象，`uint16` 字段 `id` 从 0 到 65,535 循环两次。对象创建不计时。分阶段写法保存筛选后的对象 Vector，求和时还会保存映射后的 `uint16` Vector。融合写法直接读取属性，遍历期间将源容器登记为 GC 根。

筛选条件 `id < 32768` 保留 65,536 个对象。求和前先把每个 ID 乘以三并转为 `uint16`，预期总和为 1,789,558,784。每批结束后校验结果。测试环境和计时方法与 Map 基准相同，每批调用五次，预热一轮，交替测量九轮，独立运行五次。表中加速比为两列耗时中位数之比，实际收益受对象布局和筛选比例影响。

## Slice fusion / 切片融合

```sh
php bin/tpc.php benchmark/container-fusion/slice-workload.php --job 1 --optimize 2 --output ./slice-fusion
./slice-fusion
```

Use `.\slice-fusion.exe` on Windows. The input is a Vector of 1,048,576 `uint16` values repeating 0 through 65,535. Input construction is outside the timed region. The staged path saves each intermediate Vector. The fused path uses the same bounds and arithmetic in a single chain.

| Pipeline / 调用链 | Staged / 分阶段 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `slice(262144, 524288) → reduce` | 2.3714 ms | 1.0033 ms | 2.36× |
| `filter → slice(8192, 8192) → reduce` | 2.7181 ms | 0.0768 ms | 35.39× |
| `filter → slice(516096, 8192) → reduce` | 2.7401 ms | 2.4587 ms | 1.11× |

The first case sums the middle half without copying it. The next two select even numbers and sum pages of equal size. The early page requires inspecting only 32,767 input elements. The last page requires 1,048,575. This difference explains why early termination matters more than removing the intermediate vectors for this workload. Results depend on page position, selectivity and hardware.

On the same Windows x64 machine, each run alternated the order of the two paths, discarded one warm-up pair and measured nine pairs of ten calls per path. The program verifies the sum after every batch (17,179,607,040, 201,318,400 and 469,753,856 per call, respectively). Each time is the median of five independent runs' per-call medians. Speedups are ratios of the two time columns.

Windows 下将输出和运行路径改为 `.\slice-fusion.exe`。输入为 1,048,576 个 `uint16`，取值从 0 到 65,535 循环重复。输入构造不计时。分阶段写法保存每个中间 Vector，融合写法使用相同的切片边界和运算，直接链式调用。

第一组对中间一半元素求和，融合后省去了切片复制。后两组筛选偶数后分别对靠前的一页和最后一页求和。两页大小相同，前者只需检查 32,767 个输入元素，后者需要检查 1,048,575 个。这个例子中，提前停止遍历比省去中间容器带来的收益更大。实际加速比取决于分页位置、命中率和硬件。

在上述 Windows x64 机器上，两种写法交替先后顺序，预热一轮，再测九轮，每批调用十次。每批结束后校验总和，三组单次结果依次为 17,179,607,040、201,318,400 和 469,753,856。每次运行取单次调用耗时的中位数，独立运行五次后再取中位数。加速比为两列耗时之比。

### Runtime pagination / 动态分页参数

The same command also measures `sumDynamicPage()`. It takes both `$offset` and `$length` as `int` parameters. Each row compares a saved filter result and slice with the chained `filter → slice → reduce` in the same binary. The table uses five independent runs and the timing protocol above. These historical results predate phase 13, when negative bounds still used the staged fallback. See the filtered tail benchmark below for the current implementation.

| `slice($offset, $length)` | Staged / 分阶段 | Chained / 链式调用 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `8192, 8192` | 2.5947 ms | 0.0827 ms | 31.37× |
| `516096, 8192` | 2.4322 ms | 2.4581 ms | 0.99× |
| `-8192, 8192` | 3.2960 ms | 3.2574 ms | 1.01× |

The early page stops at input 32,767. The last two rows select the same 8,192 even values and check the same sum of 469,753,856. The positive offset scans almost the entire source. At the time, the negative offset required counting all matches. Neither showed a meaningful speedup. Compare the two paths within each row, as system load varied between measurements.

同一条命令还会测量 `sumDynamicPage()`。该函数用两个 `int` 参数接收偏移量和长度。在同一个二进制程序中，分别测量显式保存筛选结果和切片的写法，以及直接串联 `filter → slice → reduce` 的写法。按上面的计时方法独立运行五次。下表为第十三期之前的历史数据，当时负偏移会回退到分阶段执行。新版性能见下方的筛选后负数切片基准。

靠前的一页在检查第 32,767 个输入元素时就能停止。后两行取到相同的 8,192 个偶数，校验总和均为 469,753,856。正偏移几乎需要遍历所有输入，当时负偏移需要先得到匹配总数，两者都没有明显加速。测量期间系统负载有波动，建议比较同一行的两种写法。

## Indexed lookups / 按下标查询

```sh
php bin/tpc.php benchmark/container-fusion/lookup-workload.php --job 1 --optimize 2 --output ./lookup-fusion
./lookup-fusion
```

On Windows use `.\lookup-fusion.exe`. Both paths filter 1,048,576 `uint16` inputs (0 through 65,535 repeated 16 times) for even values. The `getOrDefault()` case also multiplies each retained value by three and narrows it to `uint16`. Its baseline already fuses `filter → map`. Saving the result in a local Vector forces the baseline to finish the transform before querying it. The chained version can stop at the requested position.

| Pipeline / 调用链 | Staged / 分阶段 | Fused / 融合 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `filter → map → getOrDefault(8192, 1)` | 2.4547 ms | 0.0124 ms | 197.96× |
| `filter → keyExists(8192)` | 2.5630 ms | 0.0172 ms | 149.01× |
| `filter → map → getOrDefault(524288, 1)` | 2.4668 ms | 0.8657 ms | 2.85× |
| `filter → keyExists(524288)` | 2.5656 ms | 1.0737 ms | 2.39× |

Position 8,192 requires reading 16,385 inputs and yields `49152` or `true`. Position 524,288 is just past the final match but below the source size. The query has to scan the entire input to return `1` or `false`. Early termination accounts for most of the gain on a hit. The full scan still avoids building the result Vector.

Measurements used the Windows x64 setup above. Construction is outside the timed region. One warm-up pair precedes nine measured pairs of five calls per path, alternating which path runs first. Every batch checks its result. The table reports the median of five independent per-run medians and the ratio of the two time columns.

Windows 下将输出和运行路径改为 `.\lookup-fusion.exe`。两种写法都从 1,048,576 个 `uint16` 中筛选偶数，输入从 0 到 65,535 循环 16 次。`getOrDefault()` 还把每个保留的值乘以三并转换为 `uint16`。它的对照组已经融合 `filter → map`，查询前会将结果保存到局部 Vector。直接串联查询时，找到目标下标即可停止。

下标 8,192 只需检查前 16,385 个输入，结果为 `49152` 或 `true`。下标 524,288 刚好超出筛选结果的范围，但小于源容器长度，必须扫描全部输入才能返回 `1` 或 `false`。靠前命中时，大部分收益来自提前停止。完整扫描也省去了结果 Vector 的构造。

沿用上述 Windows x64 环境，输入构造不计时。预热一轮，再交替先后顺序测量九轮，每种写法每批调用五次并校验结果。每次运行取单次耗时的中位数，独立运行五次再取中位数，加速比为两列耗时之比。

## Eliminating unused maps / 消除未使用的映射

Run this workload with the compiler from `47931ab4` (phase 8) and again with the updated compiler. Use the same source file, PHP-X SDK and optimization level. Keep the two executables separate. The workload is new in phase 9, so supply its path to the older compiler as well.

```sh
php bin/tpc.php benchmark/container-fusion/map-elision-workload.php --job 1 --optimize 2 --output ./map-elision
./map-elision
```

Use `.\map-elision.exe` on Windows. The baseline already fuses the operations and does not allocate a result Vector. Inspect the generated C++ for `query()`. The older version emits three reductions. The new version reads the size for the first query, computes slice bounds for the second and retains only the filter and count for the third.

| Pipeline / 调用链 | Phase 8 / 第八期 | Phase 9 / 第九期 |
| --- | ---: | ---: |
| `uint16 → map → count` | 86,150 ns | 80.19 ns |
| `string → map → slice → count` | 16,237,600 ns | 72.87 ns |
| `uint16 → filter → map → count` | 7,464,450 ns | 175,456.25 ns |

Each Vector has 262,144 elements. The first query multiplies IDs by ten and narrows to `uint16`. The second compares alternating labels with `'ok'` and alternates the slice offset between 0 and 1. The third selects IDs below 32,768 and maps each match to the string `'kept'`. The checked counts are 262,144, either 262,144 or 262,143, and 131,072, respectively.

The first two queries become O(1) in the input length. At this scale the measured times include call and timing-loop overhead. The third still scans the input but skips the string conversion for every match (42.54× here). Different compilers may already eliminate some redundant arithmetic. These results depend on input size and element type.

Measurements used the Windows x64 machine above. Input creation is outside the timed region. For each case the program doubles the batch size from two calls until it takes at least 5 ms or reaches 1,048,576 calls. It checks every batch and reports the median time per call over nine measured batches. The table shows the median of five process runs per compiler, alternating which executable runs first.

用第八期编译器（`47931ab4`）和新版编译器分别编译同一份基准代码，使用相同的 PHP-X SDK 和优化级别，分别保留两个可执行文件。这份基准在第九期新增，运行旧编译器时也要指定这份源文件的路径。Windows 下将输出和运行路径改为 `.\map-elision.exe`。第八期已经融合了这些操作，不创建结果 Vector。查看 `query()` 的 C++ 代码可以看到，原来的三次累加遍历分别变为直接读取大小、计算切片边界、只筛选并计数。

每个 Vector 有 262,144 个元素。第一组把 ID 乘以十并转为 `uint16`。第二组把交替出现的标签与 `'ok'` 比较，切片偏移量交替取 0 和 1。第三组筛选小于 32,768 的 ID，把每个匹配项映射为字符串 `'kept'`。三组依次校验结果 262,144、262,144 或 262,143、131,072。

前两组相对于输入长度的复杂度降为 O(1)，测得的耗时包含调用和计时循环开销。第三组仍需遍历输入，省去了每个匹配项的字符串转换，本次约加速 42.54 倍。部分 C++ 编译器本身也能消除冗余算术，实际收益与编译器、输入规模和元素类型有关。

沿用上述 Windows x64 环境，输入构造不计时。每组从每批两次调用开始翻倍，直到耗时达到 5 ms 或每批达到 1,048,576 次。程序逐批校验结果，记录九批单次调用耗时的中位数。两个可执行文件交替先后顺序，各独立运行五次，表中报告五次结果的中位数。

## Slicing Map projections / Map 投影切片

Compile `projection-slice-workload.php` once with the phase 9 compiler (`ab1cbe47`, PHP-X `5d84a29`) and again with phase 10 and its matching PHP-X headers. Use the same workload file for both versions, since the earlier checkout does not include it. Keep the resulting executables separate.

```sh
php bin/tpc.php benchmark/container-fusion/projection-slice-workload.php --job 1 --optimize 2 --output ./projection-slice
./projection-slice
```

Use `.\projection-slice.exe` on Windows. Each map has 65,536 `uint16` keys and values. Each query sums 1,024 entries. Phase 9 builds a projection Vector and a slice Vector before reducing. Phase 10 reduces the selected entries directly. The workload computes reference sums from the same Map before timing because hash iteration order can vary. OrderedMap key sums are 1,048,064 and 66,584,064.

| Pipeline / 调用链 | Phase 9 / 第九期 | Phase 10 / 第十期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Map `values → slice(512, 1024) → reduce` | 277.19 µs | 6.74 µs | 41.13× |
| Map `values → slice(-1024, 1024) → reduce` | 292.49 µs | 237.11 µs | 1.23× |
| OrderedMap `keys → slice(512, 1024) → reduce` | 994.76 µs | 13.70 µs | 72.61× |
| OrderedMap `keys → slice(-1024, 1024) → reduce` | 930.99 µs | 15.48 µs | 60.14× |

The hash table has forward iterators. The early page needs only 1,536 entries, while the last page requires walking the entire table. OrderedMap can seek from the closer end and still process the selected keys in ascending order.

On the Windows x64 setup above, construction and reference sums are outside the timed region. Each case checks its total after each batch of ten calls, discards one warm-up batch and reports the median per-call time across nine measured batches. The table uses the median of five independent runs per version, alternating which executable runs first. Speedups are ratios of column medians. Timings varied substantially between runs, especially the phase 9 OrderedMap early page (500–1,933 µs). Treat these numbers as local measurements.

使用第九期编译器（`ab1cbe47`、PHP-X `5d84a29`）和第十期编译器及其配套的 PHP-X 头文件分别编译同一份 `projection-slice-workload.php`，保留两个可执行文件。第九期仓库没有这份新基准，运行时请指定同一份源文件。Windows 下输出和运行路径使用 `.\projection-slice.exe`。

两个容器各有 65,536 个 `uint16` 键值对，每次取 1,024 项求和。第九期先构造完整投影和切片两个 Vector，再累加。第十期直接累加选中的条目。普通 Map 遍历顺序可能变化，程序在计时前从同一张表提取值并计算校验和。OrderedMap 的两页键之和依次为 1,048,064 和 66,584,064。

普通 Map 只能向前遍历。靠前的一页只需经过 1,536 项，最后一页仍要经过整张表。OrderedMap 可以从较近的一端定位，再按键升序处理选中的元素。

沿用上述 Windows x64 环境，构造容器和计算校验和不计时。每批调用十次并校验结果，预热一批后测量九批，取每次调用耗时的中位数。两个版本交替先后顺序，各独立运行五次，再对结果取中位数。加速比为两列中位数之比。不同轮次的耗时波动较大，尤其是第九期 OrderedMap 靠前的一页（500–1,933 µs），表中数字仅代表本机测量结果。

## Fusing foreach with a pipeline / foreach 与容器算法融合

Compile `foreach-workload.php` twice, keeping the executables separate. The phase 10 baseline uses TPC `994662ae` and PHP-X `213a09b`. Use the same source file and the corresponding PHP-X headers for both builds. The Windows output name ends in `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/foreach-workload.php --job 1 --optimize 2 --output ./foreach-workload
./foreach-workload
```

The input contains four ascending runs of 65,536 `uint16` values. Half pass `$n < 32768`. Each product `$n * 3` narrows to `uint16` before addition. Phase 10 already fuses the two transforms but writes all 131,072 matches to a Vector before iteration. Phase 11 feeds each match directly to the loop. With the early break, the first 1,024 inputs all match, so the loop only visits 1,024 elements.

| `filter → map → foreach` | Phase 10 / 第十期 | Phase 11 / 第十一期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Full traversal / 完整遍历 | 639.122 µs | 371.673 µs | 1.72× |
| Break after 1,024 matches / 命中 1,024 项后退出 | 607.920 µs | 1.645 µs | 369.56× |

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Each run excludes setup, warms up one batch and reports the median time per call over nine batches of 40 calls. Each batch checks the sum per call against 3,579,117,568 or 1,571,328. Each column shows the median of five runs, alternating which executable went first. Speedups divide the two medians. The early exit result depends heavily on where matches occur.

用第十期的 TPC（`994662ae`）和 PHP-X（`213a09b`）以及第十一期配套的编译器和头文件分别编译同一份 `foreach-workload.php`，保留两个可执行文件。Windows 下输出文件名加 `.exe`。

输入是四轮从 0 递增到 65,535 的 `uint16`，共 262,144 项。筛选条件 `$n < 32768` 保留一半元素，每项乘以 3 后按 `uint16` 截断再累加。第十期已融合两次算法调用，但进入循环前仍会把 131,072 个结果写入 Vector。第十一期直接把每个结果交给循环体。提前退出的用例中，前 1,024 项全部命中，因此只需访问 1,024 项。

测试环境同上。每批调用 40 次，构造容器不计时。程序按每次完整遍历 3,579,117,568、提前退出 1,571,328 校验每批总和。预热一批后测量九批，取单次调用耗时的中位数。两个版本交替先后顺序，各独立运行五次，表中取五次结果的中位数，加速比为两列中位数之比。提前退出的实际收益取决于命中元素的位置。

## Indexed reads after a pipeline / 调用链下标读取

Compile the same `index-workload.php` before and after this change. The baseline uses the phase 11 compiler and headers (TPC `5b56c46a`, PHP-X `d3b2644`). Keep each executable with its matching build. On Windows use the `.exe` suffix.

```bash
php bin/tpc.php benchmark/container-fusion/index-workload.php --job 1 --optimize 2 --output ./index-workload
./index-workload
```

The Vector contains 262,144 `uint16` elements, four ascending runs of 0 through 65,535. Every query multiplies the selected value by three with `uint16` truncation. The filtered cases retain even numbers. Each batch reads 128 successive result positions, starting at the index shown below.

| Pipeline / 调用链 | First index / 起始下标 | Phase 11 / 第十一期 | Phase 12 / 第十二期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: | ---: |
| `map → []` | 100,000 | 848.9086 µs | 0.0297 µs | 28,582.78× |
| `filter → map → []` | 1,024 | 791.4594 µs | 1.8281 µs | 432.94× |
| `filter → map → []` | 130,944 | 752.0406 µs | 253.9805 µs | 2.96× |

Phase 11 already fused `filter → map` but filled an entire Vector for each read. Phase 12 can compute one mapped value in constant time when positions are preserved. With filtering, each query starts at the beginning and scans until its match. The last batch covers the final 128 matches. The large ratio for `map` reflects the cost of constructing a large temporary Vector for one read. It does not apply to reading multiple elements of a result that was computed once.

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Each run excludes setup, checks every batch against an independent sum, discards one warm-up batch and reports the median per-query time over nine batches. Five runs per version alternate which executable runs first. The table gives the median of those runs and the ratio of the medians.

使用第十一期和第十二期的 TPC 及对应 PHP-X 头文件分别编译同一份 `index-workload.php`，保留两个可执行文件。输入为 262,144 个 `uint16`，由四轮从 0 到 65,535 的递增序列组成。映射把每项乘以 3 后按 `uint16` 截断，过滤条件保留偶数。每批从表中给出的结果下标开始，连续读取 128 个位置。

第十一期已经融合 `filter → map`，但每次读取仍会构造完整的结果 Vector。第十二期在位置不变时直接定位并计算一项。过滤后，每次查询都从头开始扫描，到目标项为止。最后一组读取的是最后 128 个匹配项。第一行的高加速比来自省去每次读取前构造大容器的开销。如果先算出结果并保存，再多次读取，就不适用这一加速比。

测试环境同上。容器初始化不计时，每批都用独立计算的总和校验。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，各独立运行五次，表中取五次结果的中位数，加速比为两列中位数之比。

## Negative slices after filtering / 筛选后的负数切片

Compile `filtered-tail-workload.php` once per version with matching PHP-X headers. Use the same workload file in both builds. Phase 12 uses TPC `f3485035` and PHP-X `71755d8`. Keep the executables separate and add `.exe` on Windows.

```bash
php bin/tpc.php benchmark/container-fusion/filtered-tail-workload.php --job 1 --optimize 2 --output ./filtered-tail
./filtered-tail
```

The Vector stores 262,144 `uint16` values in four runs of 0 through 65,535. The filter keeps the 131,072 even values. Each query sums the selected matches. The first row uses a literal offset with no length. The other rows pass signed integer arguments at runtime.

| `filter → slice → reduce` | Phase 12 / 第十二期 | Phase 13 / 第十三期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `slice(-1024)` | 691.670 µs | 6.995 µs | 98.88× |
| `slice(-2048, -1024)` | 783.470 µs | 8.310 µs | 94.28× |
| `slice(0, -1024)` | 1,330.175 µs | 568.090 µs | 2.34× |
| `slice(1024, 1024)` | 8.315 µs | 8.385 µs | 0.99× |

A small tail benefits most. Phase 12 materialized the filtered Vector for negative bounds. Phase 13 finds the cutoff from the end and sums in forward order. Excluding the last 1,024 matches still leaves 130,048 values to add. The positive control was already fused and the difference is within run-to-run variation. Sparse matches or large tails may require scanning most of the source twice.

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Before timing, the workload saves the filter and slice results separately and sums the page to obtain a reference. Every batch of 20 calls checks its total. After one warm-up batch, each run reports the median time per query across nine batches. Each table entry is the median of five independent runs, alternating which version went first. Speedups divide column medians.

用同一份 `filtered-tail-workload.php` 分别配合第十二期和第十三期的 TPC、PHP-X 头文件编译，保留两个可执行文件。Windows 下文件名加 `.exe`。输入是 262,144 个 `uint16`，由四轮从 0 到 65,535 的递增序列组成。筛选后保留 131,072 个偶数，每次查询对选中的匹配项求和。第一行使用字面量并省略长度，后三行使用运行时参数。

取末尾少量匹配项的收益最大。第十二期遇到负数边界会构造筛选结果 Vector，第十三期从末尾定位边界，再按原顺序求和。排除最后 1,024 项后仍要累加 130,048 项。正偏移对照组此前已可融合，两次测量的差异在各轮波动范围内。匹配项稀疏或取出的尾部很长时，可能需要扫描大部分输入两次。

测试环境同上。计时前先分步保存筛选结果和切片并累加，得到校验值。每批调用 20 次并校验总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，各独立运行五次。表中数据取五次结果的中位数，加速比为两列中位数之比。

## Dynamic pages in foreach / foreach 动态分页

Compile `foreach-page-workload.php` with phase 13 (TPC `72bf1d16`) and phase 14 using PHP-X `a6d391d` for both. Keep the executables separate. On Windows, add the `.exe` suffix.

```bash
php bin/tpc.php benchmark/container-fusion/foreach-page-workload.php --job 1 --optimize 2 --output ./foreach-page
./foreach-page
```

Each query filters a Vector of 262,144 `uint16` values for even numbers, selects 1,024 matches, triples them with `uint16` truncation and sums each mapped value plus its page index. The input repeats 0 through 65,535 four times. The control uses `slice($offset, $size)`. The other cases use `slice($tail ? -$size : $offset, $size)`. The early page skips 1,024 matches. The tail selects the final 1,024 matches.

| Selection / 选页方式 | Phase 13 / 第十三期 | Phase 14 / 第十四期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Variable offset / 变量偏移对照 | 6.315 µs | 5.772 µs | 1.09× |
| Conditional offset, early page / 条件式偏移，靠前页 | 781.600 µs | 6.550 µs | 119.33× |
| Conditional offset, last page / 条件式偏移，末页 | 713.508 µs | 5.572 µs | 128.05× |
| Early page, break after 16 / 靠前页，处理 16 项后退出 | 673.293 µs | 3.143 µs | 214.22× |

Both compilers already stream the control case and its run times overlap. For the conditional offset, phase 13 built the complete filtered Vector, a slice and a mapped Vector. Phase 14 passes the chosen offset to the loop, so it can stop as soon as the body breaks. A negative offset first requires finding the page boundary from the end. The gains depend on where the requested matches occur.

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Setup and reference sums are outside timing. Every batch checks 40 calls against an independent calculation. Each process discards one warm-up batch and reports the median time per query over nine batches. The table shows the medians of five runs per version, alternating execution order. Speedups are ratios of those medians.

用第十三期和第十四期的编译器分别编译同一份 `foreach-page-workload.php`，使用相同的 PHP-X 头文件，保留两个可执行文件。Windows 下文件名加 `.exe`。

输入为 262,144 个 `uint16`，由四轮从 0 到 65,535 的递增序列组成。每次查询保留偶数，取其中 1,024 项，乘以 3 后按 `uint16` 截断，再把每项的值和页内下标相加。对照组使用 `slice($offset, $size)`，其余三组使用 `slice($tail ? -$size : $offset, $size)`。靠前页跳过前 1,024 个匹配项，末页取最后 1,024 个匹配项。

两个版本都已融合变量偏移对照组，耗时范围有重叠。使用条件式偏移时，第十三期会先生成完整筛选结果、切片和映射结果三个 Vector。第十四期直接使用选定的偏移量，循环体遇到 `break` 就停止。负偏移需要先从末尾定位边界，实际收益取决于匹配项的位置。

测试环境同上。构造容器和计算校验值不计时。每批调用 40 次，用独立计算的结果校验总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，各独立运行五次。表中数据取五次结果的中位数，加速比为两列中位数之比。

## Phase 15 / 第十五期 · Native objects in `foreach` / 用 `foreach` 遍历原生对象

Compile `native-foreach-workload.php` with phase 14 (TPC `55b06d79`) and phase 15, both using PHP-X `a6d391d`. Keep the two binaries separate. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/native-foreach-workload.php --job 1 --optimize 2 --output ./native-foreach
./native-foreach
```

Each query filters 131,072 distinct Native objects whose `uint16` IDs run from 0 to 65,535 twice. Half match `id < 32768`. The object loop sums IDs directly. The projection loop triples each ID, narrows it to `uint16` and sums the results. A limit of zero visits all 65,536 matches. The early exit visits the first 1,024 matches.

| Loop / 循环 | Phase 14 / 第十四期 | Phase 15 / 第十五期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Object, all / 对象，全量 | 2,787.05 µs | 655.49 µs | 4.25× |
| Projection, all / 标量投影，全量 | 880.90 µs | 339.35 µs | 2.60× |
| Object, first 1,024 / 对象，前 1,024 项 | 2,315.46 µs | 86.02 µs | 26.92× |
| Projection, first 1,024 / 标量投影，前 1,024 项 | 807.93 µs | 86.72 µs | 9.32× |

Phase 14 already combined `filter()->map()` but still stored the projected values before entering the loop. Phase 15 eliminates the result Vector in both cases. It still checks all 131,072 pointers before the first iteration. Early exit saves subsequent field reads and transforms. Its cost still grows with the number of input slots.

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Object construction and independent reference sums are outside timing. Each batch checks the sum of ten queries. Each process discards one warm-up batch and reports the median time per query across nine measured batches. The table gives medians of five runs per compiler, alternating the order, and ratios of the medians.

用第十四期和第十五期的编译器分别编译同一份 `native-foreach-workload.php`，PHP-X 均使用 `a6d391d`。分别保存可执行文件，Windows 下文件名加 `.exe`。

输入为 131,072 个不同的原生对象，`uint16` 类型的 `id` 从 0 到 65,535 重复两轮。`id < 32768` 命中一半对象。对象组直接累加 `id`，标量投影组把 `id` 乘以 3 后按 `uint16` 截断再累加。限制为 0 时遍历全部 65,536 个匹配项，提前退出组只处理前 1,024 个匹配项。

第十四期已能合并 `filter()->map()`，进入循环前仍需保存映射结果。第十五期两组都省去了结果 Vector。首次迭代前仍要检查全部 131,072 个指针。提前退出能省去后续属性读取和变换，耗时仍随输入槽位数量增长。

测试环境同上。构造对象和独立计算校验值不计时。每批查询 10 次并校验总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，各独立运行五次。表中数据取五次结果的中位数，加速比为两列中位数之比。

## Phase 16 / 第十六期 · Short-circuit queries on Native objects / 原生对象短路查询

Compile `native-query-workload.php` with phase 15 (TPC `0b1451b5`) and phase 16 using the same PHP-X headers (`a6d391d`). Keep the binaries separate. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/native-query-workload.php --job 1 --optimize 2 --output ./native-query
./native-query
```

The Vector holds 131,072 distinct Native objects. Their `uint16` IDs run from 0 to 65,535 twice. Each query selects the 65,536 objects with odd IDs. Both successful identity searches use `$rows[2047]`, at zero-based position 1,023 after filtering. The miss uses a new object with ID 2,047.

| Query / 查询 | Phase 15 / 第十五期 | Phase 16 / 第十六期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `first()` | 2,273.48 µs | 120.06 µs | 18.94× |
| `last()` | 2,256.56 µs | 81.86 µs | 27.57× |
| `isEmpty()` | 2,298.08 µs | 82.32 µs | 27.92× |
| `contains()`, hit / 命中 | 2,294.86 µs | 125.62 µs | 18.27× |
| `indexOf()`, hit / 命中 | 2,367.96 µs | 82.64 µs | 28.65× |
| `indexOf()`, miss / 未命中 | 2,395.78 µs | 337.34 µs | 7.10× |

Phase 15 built the filtered Vector before searching. Phase 16 first checks all input pointers for uninitialized slots, then evaluates the predicate only as far as needed. `last()` searches this Vector from the back. A miss evaluates the predicate on all objects but still saves the allocation. Early hits still pay for a linear scan of pointers.

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Construction and target selection are outside timing. Each batch checks the sum of five queries against the expected result. Each process discards a warm-up batch and reports the median per-query time over nine batches. The table shows medians of five runs per version, alternating execution order, and ratios of those medians.

用第十五期和第十六期的 TPC 分别编译同一份 `native-query-workload.php`，PHP-X 均使用 `a6d391d`。分别保留两个可执行文件，Windows 下加 `.exe` 后缀。

Vector 中有 131,072 个不同的原生对象。`uint16` 类型的 ID 从 0 到 65,535 重复两轮。每次查询保留 ID 为奇数的 65,536 个对象。两组命中查询都查找 `$rows[2047]`，对应筛选后从零开始计数的下标 1,023。未命中组查找另一个 ID 同为 2,047 的新对象。

第十五期先生成筛选结果 Vector 再查找。第十六期先检查全部输入指针是否有空槽，再按需执行筛选条件。`last()` 从 Vector 尾部反向查找。未命中时仍需对全部对象执行筛选，但可以省去结果容器。即使很早命中，指针检查的耗时仍随输入规模线性增长。

测试环境同上。构造对象和选取目标不计时。每批查询五次并校验结果总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，各独立运行五次。表中数据取五次结果的中位数，加速比为两列中位数之比。

## Phase 17 / 第十七期 · Indexed reads on Native objects / 原生对象下标访问

Compile `native-lookup-workload.php` with phase 16 (TPC `5a94399d`) and phase 17, both using PHP-X `a6d391d`. Keep the two executables separate. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/native-lookup-workload.php --job 1 --optimize 2 --output ./native-lookup
./native-lookup
```

The Vector holds 131,072 distinct Native objects with `uint16` IDs running from 0 to 65,535 twice. The Map uses the first 32,768 objects, keyed by their IDs as `uint32`. The first case triples each ID and narrows the product to `uint16`. All other cases select odd IDs. Vector position 1,023 after filtering has ID 2,047. Position 65,536 is just past the last match. Map key 2,048 exists in the source but fails the filter.

| Lookup / 查询 | Phase 16 / 第十六期 | Phase 17 / 第十七期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Vector `map(...)[32768]` | 2,593.32 µs | 150.68 µs | 17.21× |
| Vector `filter(...)[1023]` | 2,303.90 µs | 79.50 µs | 28.98× |
| Vector `keyExists(1023)` | 2,409.34 µs | 82.12 µs | 29.34× |
| Vector `getOrDefault(1023, ...)`, hit / 命中 | 2,358.90 µs | 85.00 µs | 27.75× |
| Vector `getOrDefault(65536, ...)`, miss / 未命中 | 2,280.28 µs | 283.26 µs | 8.05× |
| Map `filter(...)[2047]` | 1,860.02 µs | 112.14 µs | 16.59× |
| Map `keyExists(2048)`, rejected / 被过滤 | 1,808.68 µs | 113.54 µs | 15.93× |

Phase 16 built the transformed container before lookup. Phase 17 checks the input pointers first, then maps one position, scans to the requested match or tests the entry at the original Map key. The pointer check is linear in the input size even for a direct key lookup. A filtered miss may still evaluate the predicate for every element.

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Setup and fallback construction are outside timing. Each batch checks the sum of five lookups. Each process discards one warm-up batch and reports the median per-query time across nine batches. The table gives medians of five runs per compiler, alternating execution order, and ratios of the medians.

分别用第十六期和第十七期的 TPC 编译 `native-lookup-workload.php`，PHP-X 均使用 `a6d391d`。分别保留两个可执行文件，Windows 下加 `.exe` 后缀。

Vector 包含 131,072 个不同的原生对象，`uint16` 类型的 ID 从 0 到 65,535 重复两轮。Map 取前 32,768 个对象，以 ID 作为 `uint32` 类型的键。第一组将 ID 乘以 3 后按 `uint16` 截断。其余各组只保留 ID 为奇数的对象。筛选后 Vector 下标 1,023 对应 ID 2,047，下标 65,536 刚好越界。Map 的键 2,048 在源容器中存在，但对应的对象没有通过筛选。

第十六期先生成转换结果容器，再执行查找。第十七期先检查输入指针，再按需映射目标元素、扫描到指定的命中项，或按 Map 原键找到对应条目并判断筛选条件。即使可以直接按键定位，指针检查的耗时仍随输入规模线性增长。筛选后查找失败时，仍可能需要对全部元素执行筛选条件。

测试环境同上。容器和默认对象的构造不计时。每批查询五次并校验结果总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，各独立运行五次。表中数据取五次结果的中位数，加速比为两列中位数之比。

## Phase 18 / 第十八期 · Slicing filtered Native objects / 筛选原生对象后切片

Compile `native-slice-workload.php` with phase 17 (TPC `3bc1c93b`) and phase 18 using the same PHP-X headers (`a6d391d`). Keep the executables separate. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/native-slice-workload.php --job 1 --optimize 2 --output ./native-slice
./native-slice
```

Each query filters a Vector of 131,072 distinct Native objects. Their `uint16` IDs run from 0 to 65,535 twice. Keeping odd IDs gives 65,536 matches. The early page uses `slice(1024, 1024)` and the last page uses `slice(-1024, 1024)`. Both bounds are runtime arguments. Page queries return a Vector and check its size and endpoint IDs. Sum queries triple each ID, narrow it to `uint16` and reduce into an `int`.

| Query / 查询 | Phase 17 / 第十七期 | Phase 18 / 第十八期 | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Return early page / 返回靠前页 | 2,650.20 µs | 180.62 µs | 14.67× |
| Return last page / 返回末页 | 2,536.40 µs | 176.46 µs | 14.37× |
| Count early page / 靠前页计数 | 2,613.28 µs | 163.32 µs | 16.00× |
| Map and sum early page / 靠前页映射求和 | 2,587.22 µs | 168.40 µs | 15.36× |
| Map and sum last page / 末页映射求和 | 2,567.28 µs | 183.92 µs | 13.96× |
| Map and sum `slice(0, -1024)` / 排除末尾 1,024 项后映射求和 | 4,208.84 µs | 630.50 µs | 6.68× |

Phase 17 stored the full filtered Vector before slicing. Phase 18 checks all input pointers before locating the page. It stores only the requested objects for a returned page and builds no intermediate Vector for a count or sum. The final case still processes 64,512 matches, so it saves less time than a short page.

Windows x64, Intel Core i7-7700HQ, MSVC 14.52 (`/O2`), PHP 8.5.13 ZTS. Setup and independent reference calculations are outside timing. Each batch checks the sum of five query results. Each process discards a warm-up batch and reports the median time per query over nine batches. The table shows medians of five runs per compiler, alternating execution order, and ratios of the medians.

用第十七期和第十八期的 TPC 分别编译同一份 `native-slice-workload.php`，PHP-X 均使用 `a6d391d`。分别保留两个可执行文件，Windows 下加 `.exe` 后缀。

Vector 中有 131,072 个不同的原生对象，`uint16` 类型的 ID 从 0 到 65,535 重复两轮。每次查询保留 ID 为奇数的 65,536 个对象。靠前页使用 `slice(1024, 1024)`，末页使用 `slice(-1024, 1024)`。两个参数都在运行时传入。返回对象页时校验 Vector 的元素数和首尾 ID。映射求和时把 ID 乘以 3，按 `uint16` 截断，再用 `int` 累加。

第十七期会在切片前保存全部筛选结果。第十八期先检查所有输入指针，再定位页面。返回对象页时只保存选中的对象，计数和求和时无需中间 Vector。最后一组仍需处理 64,512 个匹配项，收益小于只取一页的情况。

测试环境同上。构造容器和独立计算校验值不计时。每批查询五次并校验结果总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，各独立运行五次。表中数据取五次结果的中位数，加速比为两列中位数之比。

## Phase 19 / 第十九期 · Built-in `count()` / 内置 `count()`

Compile `builtin-count-workload.php` with phase 18 (TPC `5aae1613`) and phase 19, using the same PHP-X headers (`a6d391d`). Keep separate executables. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/builtin-count-workload.php --job 1 --optimize 2 --output ./builtin-count
./builtin-count
```

Both versions run the same single-argument `count()` expressions. Phase 18 builds the final container and reads its size. Phase 19 counts matches directly. Each input contains 131,072 elements with `uint16` IDs from 0 to 65,535 repeated twice. The object input uses distinct Native objects. The filter keeps odd IDs. The map/filter case instead triples each ID, narrows to `uint8` and counts values below 64. Early and last pages use `slice(1024, 1024)` and `slice(-1024, 1024)`. Native page timings include all required pointer checks.

| Query / 查询 | Count / 结果 | Phase 18 / 第十八期 | Phase 19 / 第十九期 | Median paired speedup / 配对加速比中位数 |
| --- | ---: | ---: | ---: | ---: |
| `uint16` filter / 筛选 | 65,536 | 800.02 µs | 149.10 µs | 4.55× |
| `uint8` map and filter / 映射后筛选 | 32,768 | 592.10 µs | 224.54 µs | 2.42× |
| `uint16` early page / 靠前页 | 1,024 | 18.32 µs | 13.56 µs | 1.24× |
| Native filter / 原生对象筛选 | 65,536 | 9,317.76 µs | 2,516.06 µs | 3.41× |
| Native early page / 原生对象靠前页 | 1,024 | 607.74 µs | 313.42 µs | 1.40× |
| Native last page / 原生对象末页 | 1,024 | 565.68 µs | 234.88 µs | 1.23× |

Windows x64, i7-7700HQ, MSVC `/O2`, PHP 8.5.13 ZTS. Construction is outside the timed region. Each run warms up for one batch, then reports the median time per query across nine batches of five queries. Every batch checks its total. We ran 15 pairs of processes, alternating which version ran first. Timings varied between runs, so each time column shows its own median and speedup is the median of the 15 within-pair ratios. Dividing the displayed times can give a different number.

两个版本运行相同的单参数 `count()` 表达式。第十八期先生成最终容器再取长度，第十九期直接统计命中项。每组输入有 131,072 个元素，`uint16` ID 从 0 到 65,535 重复两遍。对象组使用不同的原生对象。普通筛选保留奇数 ID，映射组将 ID 乘以 3 后按 `uint8` 截断，再统计小于 64 的值。靠前页和末页分别使用 `slice(1024, 1024)` 和 `slice(-1024, 1024)`。原生对象分页耗时包含完整的指针检查。

测试环境同上。输入构造不计时。每批查询五次并检查总和，预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，配对运行 15 轮。由于轮次间耗时波动较大，表中两列耗时分别取各自的中位数，加速比则先在每轮内相除，再取 15 个比值的中位数，因此可能与表中两列耗时直接相除的结果不同。

## Phase 20 / 第二十期 · Ternary expressions in callbacks / 回调中的三元表达式

Compile `ternary-workload.php` twice, with TPC `44da2cbd` (phase 19) and phase 20. Use the same PHP-X headers (`a6d391d`) and keep the executables separate. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/ternary-workload.php --job 1 --optimize 2 --output ./ternary
./ternary
```

Each input contains 131,072 elements. The `uint16` IDs run from 0 to 65,535 twice. The Native input stores a distinct object for every position. Both builds run the same inline callbacks. In the generated C++ for these five queries, phase 19 builds nine intermediate containers. Phase 20 emits four reductions and one short-circuit search, with no intermediate containers.

| Query / 查询 | Result / 结果 | Phase 19 / 第十九期 | Phase 20 / 第二十期 | Median paired speedup / 配对加速比中位数 |
| --- | ---: | ---: | ---: | ---: |
| Filter, cap and sum / 筛选、限幅、求和 | 1,610,579,968 | 1,382.98 µs | 189.68 µs | 9.32× |
| Map to `uint8` and count / 映射为 `uint8` 后筛选计数 | 32,768 | 797.52 µs | 317.78 µs | 2.76× |
| Conditional filter and maximum / 条件筛选后求最大值 | 65,534 | 699.32 µs | 364.72 µs | 1.92× |
| Native filter, cap and sum / 原生对象筛选、限幅、求和 | 1,610,579,968 | 14,414.30 µs | 3,226.48 µs | 4.73× |
| Native first match / 原生对象首个匹配值 | 1,024 | 12,399.64 µs | 436.82 µs | 28.12× |

The sum queries keep odd IDs and cap each at 32,767. The `uint8` query triples IDs above that limit and adds seven to the rest, then counts values below 64 after narrowing. The maximum query keeps even IDs above the limit and multiples of four below it. The search caps each ID and returns the first value at least 1,024. It still checks all Native input pointers before stopping the mapping and filtering early. The benefit depends on where the first match occurs.

Windows x64, i7-7700HQ, MSVC `/O2`, PHP 8.5.13 ZTS. Each process excludes input construction, warms up for one batch and reports the median time per query over nine batches of five queries. Every batch checks its total. The table shows median times over 15 process pairs with alternating execution order. To account for timing variation, speedup is the median of the 15 within-pair ratios, which can differ from dividing the two time columns.

每组输入含 131,072 个元素，`uint16` ID 从 0 到 65,535 重复两遍。原生对象组的每个位置都存放不同的对象。两个版本执行相同的内联回调。对比生成的 C++，第十九期的五个查询合计创建九个中间容器，第二十期生成四次归约和一次短路查询，省去全部中间容器。

两组求和都保留奇数 ID，每项上限为 32,767。`uint8` 组将超过上限的 ID 乘以 3，其余加 7，按 `uint8` 截断后统计小于 64 的值。求最大值时，上限以上保留偶数，其余保留 4 的倍数。首项查询先对 ID 限幅，返回首个不小于 1,024 的值。该查询仍检查全部原生对象指针，映射和筛选可以在命中后停止，收益取决于首次命中的位置。

测试环境同上。构造输入不计时。每批执行五次并校验结果总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，配对运行 15 轮。耗时列分别取各自的中位数。为降低轮次间耗时波动的影响，加速比先在每轮内相除，再取 15 个比值的中位数，因此可能与两列耗时直接相除的结果不同。

## Phase 21 / 第二十一期 · Single-use temporaries / 单次使用的临时变量

Compile `temporary-workload.php` with phase 20 (TPC `cebfebb8`) and phase 21 using PHP-X `a6d391d`. Keep separate executables. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/temporary-workload.php --job 1 --optimize 2 --output ./temporary
./temporary
```

Both compilers run the same code with intermediate results assigned to local variables in adjacent statements. Across five queries phase 20 builds eight transform results and one slice. Phase 21 emits four reductions and one short-circuit search without intermediate containers. Each input contains 131,072 elements with `uint16` IDs from 0 to 65,535 repeated twice. Each Native object is distinct.

| Query / 查询 | Result / 结果 | Phase 20 / 第二十期 | Phase 21 / 第二十一期 | Median paired speedup / 配对加速比中位数 |
| --- | ---: | ---: | ---: | ---: |
| Filter, cap, sum / 筛选、限幅、求和 | 1,610,579,968 | 748.58 µs | 111.28 µs | 6.38× |
| Narrow, filter, count / 定宽转换、筛选、计数 | 32,768 | 594.52 µs | 163.02 µs | 3.75× |
| Filter, slice, count / 筛选、分页、计数 | 1,024 | 263.86 µs | 11.28 µs | 29.51× |
| Native filter, cap, sum / 原生对象筛选、限幅、求和 | 1,610,579,968 | 3,824.78 µs | 1,307.38 µs | 4.42× |
| Native first match / 原生对象首个匹配项 | 1,024 | 2,829.38 µs | 107.70 µs | 30.15× |

Both sums keep odd IDs and cap each at 32,767. The narrowing query triples each ID, converts to `uint8` and counts values below 64. The page query counts `slice(1024, 1024)` after keeping odd IDs. The Native search returns the ID of the first object with ID at least 1,024. The speedup depends on the page position and how early the search succeeds. Required Native pointer checks are included.

Windows x64, i7-7700HQ, MSVC `/O2`, PHP 8.5.13 ZTS. Input creation is untimed. Each process runs a warm-up batch and nine measured batches of five queries, verifies each batch total and reports the median time per query. We alternated execution order across 15 process pairs. The time columns show separate medians. Speedup is the median of the 15 within-pair ratios and can differ from the ratio of the time columns.

两个版本执行同一份代码，中间结果都赋给相邻语句中的局部变量。五个查询中，第二十期创建八个变换结果和一个切片，第二十一期生成四次归约和一次短路查询，省去这些中间容器。每组输入有 131,072 个元素，`uint16` ID 从 0 到 65,535 重复两遍，原生对象组的每个位置存放不同的对象。

两组求和都保留奇数 ID，每项最多计入 32,767。定宽转换组将 ID 乘以 3，按 `uint8` 截断后统计小于 64 的值。分页组保留奇数 ID，再统计 `slice(1024, 1024)` 的结果数量。原生对象查询返回第一个 ID 不小于 1,024 的对象的 ID。分页位置和首个命中项的位置会影响收益，计时已包含必要的原生对象指针检查。

测试环境同上。输入构造不计时，每批执行五次并校验结果总和。预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，配对运行 15 轮。表中两列耗时分别取各自的中位数，加速比先在每轮内相除，再取 15 个比值的中位数，因此可能与两列耗时直接相除的结果不同。

## Phase 22 / 第二十二期 · Native object null checks / 原生对象非空检查

Compile `non-null-workload.php` separately with phase 21 (TPC `c3669e36`) and phase 22 using PHP-X `a6d391d`. Save the binaries under different names. On Windows, add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/non-null-workload.php --job 1 --optimize 2 --output ./non-null
./non-null
```

| Query / 查询 | Phase 21 (µs) | Phase 22 (µs) | Paired speedup / 配对加速比 |
| --- | ---: | ---: | ---: |
| `filter()->first()` | 83.963 | 0.200 | 457.46× |
| `filter()->slice($limit, 1024)->count()` | 99.331 | 6.213 | 15.96× |
| `filter()[32]` | 88.312 | 0.294 | 298.22× |
| `filter()->count()` | 500.481 | 237.944 | 2.05× |

Both versions already fuse the algorithms. A local Vector holds 131,072 distinct objects, with `uint16` IDs from 0 to 65,535 repeated twice. Every append constructs a new object. Phase 22 removes three preliminary pointer scans and the per-element argument check in the full count. No intermediate container is built in either version.

The page selects 1,024 odd IDs after skipping `$limit` matches. The other queries select IDs at least `$limit`. The threshold ranges from 256 to 415 including warm-up, so the first and 33rd matches are near the beginning. These early hits benefit most. A miss or full count still traverses the entire input.

Windows x64, i7-7700HQ, MSVC `/O2`, PHP 8.5.13 ZTS. Input creation is untimed. Each process verifies each batch total and reports the median of nine measured batches after one warm-up batch, with 16 queries per batch. Execution order alternates across 15 process pairs. Times are separate medians. Speedup is the median of the within-pair ratios.

分别用第二十一期和第二十二期的编译器编译同一份代码，保留两个可执行文件。两版均已融合，均未创建中间容器。局部 Vector 中有 131,072 个不同的对象，`uint16` ID 从 0 到 65,535 重复两遍。每次追加都直接创建对象，因此第二十二期省去了前三组查询各自的指针预扫描，以及完整计数时逐个元素的回调参数检查。

分页组跳过前 `$limit` 个奇数 ID，再取 1,024 个。其余查询筛选 ID 不小于 `$limit` 的对象。含预热在内，阈值从 256 递增到 415，首个和第 33 个匹配项都靠近开头，因此收益较大。未命中和完整计数仍需遍历全部输入。

测试环境同上。构造输入不计时，每批查询 16 次并校验结果总和。每个进程预热一批后测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，配对运行 15 轮。耗时分别取中位数，加速比则取每轮耗时比的中位数。

## Phase 23 / 第二十三期 · Short-circuit count comparisons / 数量比较短路

Compile `count-comparison-workload.php` with phase 22 (TPC `e6c1d936`) and phase 23 using PHP-X `a6d391d`. Keep separate binaries. On Windows add `.exe`.

```bash
php bin/tpc.php benchmark/container-fusion/count-comparison-workload.php --job 1 --optimize 2 --output ./count-comparison
./count-comparison
```

| Query / 查询 | Phase 22 (µs) | Phase 23 (µs) | Paired speedup / 配对加速比 |
| --- | ---: | ---: | ---: |
| `first` · `> 0` | 101.997 | 0.478 | 216.01× |
| `ten` · `>= 10` | 104.062 | 0.334 | 302.92× |
| `exact` · `=== 10` | 126.450 | 78.656 | 1.64× |
| `late` · `10 <= count` | 104.144 | 94.375 | 1.08× |
| `miss` · `!== 0` | 103.472 | 90.925 | 1.11× |

Both versions filter 131,072 consecutive `uint32` IDs starting at zero without creating a temporary Vector. Phase 22 performs five full reductions. Phase 23 emits five loops with a conditional `break` after each accepted match.

The first two queries start matching at IDs 256–575, including warm-up. The exact-count case alternates between 10 and 11 consecutive matches there. Ten requires a full traversal, while eleven disproves equality early. The late case has 0–15 matches at the end. The miss case has none. The last two cases illustrate the cost of scanning all or nearly all entries. Minor differences there can vary by compiler and machine.

Windows x64, i7-7700HQ, MSVC `/O2`, PHP 8.5.13 ZTS. Input setup is untimed. Each process checks the result total of every batch of 32 queries, discards one warm-up batch and reports the median time per query across nine batches. The binaries alternate order over 15 paired runs. Time columns are separate medians. Speedup is the median of the 15 paired ratios.

分别用第二十二期和第二十三期编译上面的程序。两版都筛选从零开始的 131,072 个连续 `uint32` ID，均不创建中间 Vector。第二十二期生成五次完整计数，第二十三期生成五个循环，每次命中后判断是否可以提前退出。

前两组从 ID 256 至 575 之间的某个位置开始命中，范围含预热。精确计数组从同样的位置开始，交替匹配连续的 10 项或 11 项。只有 10 项时需要读完整个输入，第 11 项出现时就可以提前判假。靠后命中组仅在末尾匹配 0 至 15 项，未命中组没有匹配项。这两组仍需遍历全部或几乎全部输入，较小的耗时差异会随编译器和机器变化。

环境同上。输入构造不计时，每批查询 32 次并校验结果总和。每个进程预热一批，测量九批，取单次查询耗时的中位数。两个版本交替先后顺序，配对运行 15 轮。两列耗时分别取中位数，加速比则取每轮耗时比的中位数。

## Phase 25 / 第二十五期 · Native object variables / 原生对象变量

Compile `native-variable-workload.php` with phase 23 (TPC `22791316`) and phase 25 using PHP-X `a6d391d`. Keep separate binaries and add `.exe` on Windows.

```bash
php bin/tpc.php benchmark/container-fusion/native-variable-workload.php --job 1 --optimize 2 --output ./native-variable
./native-variable
```

| Query / 查询 | Phase 23 (µs) | Phase 25 (µs) | Paired speedup / 配对加速比 |
| --- | ---: | ---: | ---: |
| `filter()->first()` | 165.825 | 0.219 | 804.38× |
| `filter()->slice($limit, 1024)->count()` | 192.531 | 6.450 | 30.96× |
| `filter()[32]` | 164.662 | 0.431 | 379.76× |
| `filter()->count()` | 600.913 | 279.350 | 2.08× |
| `fill($seed)` then / 再执行 `filter()->first()` | 94.375 | 0.581 | 157.94× |

The first four queries use 131,072 distinct objects. Each iteration assigns `new Sample()` to a local, sets its `uint16` ID and appends that local. IDs 0–65,535 occur twice. The page skips `$limit` odd IDs and counts the next 1,024. The other queries select IDs at least `$limit` (256–415 including warm-up). For the last query a checked object parameter with ID 1,000 fills a second Vector of the same length. Its first 1,024 slots are overwritten with a shared object of ID zero, so the first match is at index 1,024.

Both versions fuse the pipelines. Phase 25 removes four preliminary scans and the per-element argument check in the full count. Early hits save the most work. A miss still requires a full search.

Windows x64, i7-7700HQ, MSVC `/O2`, PHP 8.5.13 ZTS. Construction and filling are untimed. Each process checks the total for every batch of 16 queries, discards one warm-up batch and reports the median time per query over nine batches. The two binaries alternate order across 15 process pairs. Times are separate medians. Speedup is the median of the within-pair ratios.

前四组使用 131,072 个不同的对象。每次循环都用 `new Sample()` 给局部变量赋值，设置 `uint16` ID，再追加该变量。ID 从 0 到 65,535 重复两遍。分页组跳过 `$limit` 个奇数 ID，再统计接下来的 1,024 个。其余查询筛选 ID 不小于 `$limit` 的对象，含预热时阈值范围为 256 至 415。最后一组用已在入口检查的对象参数填充另一个等长 Vector，参数的 ID 为 1,000。将前 1,024 个槽位替换为同一个 ID 为零的对象后，首个匹配项位于下标 1,024。

两版均已融合。第二十五期省去四次预扫描和完整计数时逐个元素的回调参数检查。命中靠前时收益大，未命中时仍需完整搜索。

环境同上，构造和填充不计时。每批查询 16 次并校验总和。每个进程预热一批后测量九批，取单次耗时的中位数。两个版本交替先后顺序，配对运行 15 轮。耗时分别取中位数，加速比取每轮耗时比的中位数。

## Phase 24 · Two consumers / 第二十四期 · 两项统计共享一次遍历

Compile the same [workload](multiple-consumers-workload.php) once with the phase 25 compiler (`c78e3c1b`, before this change) and once with phase 24 enabled. Use PHP-X `a6d391d` for both. Keep separate binaries for the paired runs.

第二十四期在第二十五期之后实现。用第二十五期编译器（`c78e3c1b`）和本次编译器分别编译[同一份代码](multiple-consumers-workload.php)，两版均使用 PHP-X `a6d391d`。将生成的两个程序分别保存，用于配对测试。

```bash
php bin/tpc.php benchmark/container-fusion/multiple-consumers-workload.php --job 1 --optimize 2 --output ./multiple-consumers
./multiple-consumers
```

| Statistics / 统计 | Limit / 阈值 (`$n < $limit`) | Matches / 命中率 | Before / 优化前 (µs) | After / 优化后 (µs) | Paired speedup / 配对加速比 |
| --- | ---: | ---: | ---: | ---: | ---: |
| Count and sum / 计数与求和 | 0 | 0% | 143.238 | 121.088 | 1.21× |
| | 41 | 0.99% | 165.250 | 119.225 | 1.39× |
| | 2048 | 49.98% | 1007.788 | 118.513 | 8.65× |
| | 4096 | 100% | 545.300 | 114.312 | 4.77× |
| Sum and sum of squares / 求和与平方和 | 0 | 0% | 143.825 | 135.975 | 1.10× |
| | 41 | 0.99% | 159.825 | 149.700 | 1.06× |
| | 2048 | 49.98% | 1018.538 | 702.975 | 1.48× |
| | 4096 | 100% | 587.775 | 186.550 | 3.20× |

Each query filters 131,072 reproducible pseudorandom `uint16` values from 0 to 4095. The four thresholds select 0, 1,295, 65,511 and 131,072 elements. An indexed loop computes the expected results outside the timed region. Every timed query checks both results.

Reading the size of an existing Vector takes constant time. Fusion saves the writes and reads of the filtered Vector. With two reductions, it also saves a second scan of that Vector. At 0.99% matches, the two reductions gained only 6%. The benefit depends on selectivity and the work per match.

Windows x64, i7-7700HQ, MSVC `/O2`, PHP 8.5.13 ZTS. Each process discards one warm-up batch and reports the median time per query over nine batches of eight queries. The two binaries alternate order across 15 pairs. Each time column shows its own median. Speedup is the median of the 15 within-pair ratios.

每次查询从 131,072 个取值为 0 至 4095 的 `uint16` 伪随机数中筛选元素。随机种子固定，四个阈值分别命中 0、1,295、65,511 和 131,072 个元素。计时前用下标循环算出预期值，计时期间每次查询都校验两项结果。

读取现有 Vector 的长度只需常数时间。融合省去了对筛选结果的写入和读取。两次归约还可以省去对结果的第二次遍历。命中率为 0.99% 时，两次归约仅加速 6%。实际收益取决于命中率和每次命中后的计算量。

测试环境同上。每批执行 8 次查询，每个进程预热一批，再测量九批，取单次查询耗时的中位数。两个程序配对运行 15 轮，每轮交换先后顺序。两列耗时各自取中位数，加速比取 15 轮配对耗时比的中位数。

## Native container storage and returns / Native 容器存储与返回

### Batch 3 / 第三批

[Storage workload / 存储压测](native-storage-workload.php) · TPC `d87da851` → `9e82a3e9` · PHPX `6b5b76a` → `d5e3e03`

| Operation / 操作 | Iterations / 次数 | Before / 优化前 (ms) | After / 优化后 (ms) | Speedup / 加速比 |
| --- | ---: | ---: | ---: | ---: |
| Construct a private Vector per iteration / 每轮构造独占 Vector | 500,000 | 18.258 | 2.580 | 7.08× |
| Explicit Vector clear / 显式调用 `clear()`，对照组 | 500,000 | 2.139 | 1.655 | 1.29× |
| One return of a local fixed array / 局部定长数组单处返回 | 200,000 | 14.369 | 5.951 | 2.41× |

Each Vector receives one existing object. The compiler can reuse a private Vector when its capacity is unobservable. PHPX retains the allocation only when capacity is at most 64 elements. The explicit `clear()` control also varied between builds, so the 7.08× ratio applies to this workload as a whole. The fixed array stores the object in its last slot and now fills the caller’s result directly.

每个 Vector 只追加一个已有对象。若程序无法观察到独占 Vector 的容量，编译器可以复用它。PHPX 仅在容量不超过 64 个元素时保留原分配。手动调用 `clear()` 的对照组耗时也有变化，因此 7.08× 是该场景的整体实测比值。定长数组只写入最后一项，优化后直接填充调用方的结果。

### Batch 4 / 第四批

[Control flow workload / 控制流压测](native-flow-workload.php) · TPC `9e82a3e9` → `dceb0608` · PHPX `d5e3e03` for both / 两版相同

| Operation / 操作 | Iterations / 次数 | Before / 优化前 (ms) | After / 优化后 (ms) | Speedup / 加速比 |
| --- | ---: | ---: | ---: | ---: |
| Read after a guard / 条件检查后循环读取 | 2,000,000 | 8.457 | 8.091 | 1.05× |
| Multiple returns of one fixed array / 同一定长数组多处返回 | 200,000 | 15.967 | 6.305 | 2.53× |
| Forward through another function / 跨函数转发定长数组 | 200,000 | 28.276 | 6.963 | 4.06× |

The array tests alternate early and regular returns. The generated functions went from three temporary array allocation sites to zero. The caller still allocates the result. The guard removed two generated `get()` calls, but GCC emitted 193 instructions and 17 conditional jumps for `guarded()` in both builds. The 1.05× observation does not establish a repeatable gain.

两项数组测试交替执行提前返回和普通返回。生成的函数中临时数组分配点从 3 处减到 0 处，调用方仍需分配结果。控制流分析消除了生成代码中的两次 `get()` 调用，但 GCC 为两版 `guarded()` 生成的指令数均为 193，条件跳转均为 17 次。单凭 1.05× 的观测值无法确认稳定收益。

### Reproduction / 复现方法

Linux x86-64 · Intel Core i7-8700K · PHP 8.5.1 NTS · GCC 11.4 · `-O2` · `std::array<Sample, 64>`

Keep a copy of the linked script across revisions. Compile it once per version pair with the corresponding PHPX installation. Use distinct build directories and outputs. For example, set `workload` to the script path and `tag` to a unique build name.

切换版本前先保留上面链接的脚本。使用对应版本的 PHPX，分别编译同一份脚本。将 `workload` 设为脚本路径，`tag` 设为各次构建的唯一名称，分开存放构建目录和程序。

```bash
php -n bin/tpc.php "$workload" --job 1 --build-dir "build-$tag" -O2 -o "./$tag"
"./$tag"
```

Let A be the earlier build and B the later one. Batch 3 ran BAAB once. Batch 4 ran ABBA three times. Each process checks its results and prints nine timing rows. Discard the first timing row per process and take each column’s median across the remaining 16 or 48 samples per build. Speedup divides the earlier median by the later median before rounding. The two batches measure different functions, so their ratios cannot be multiplied.

A 表示优化前，B 表示优化后。第三批按 BAAB 顺序运行一次，第四批按 ABBA 顺序运行三次。每个进程校验结果并输出九行计时，舍弃首行预热数据。第三批每版保留 16 个样本，第四批每版保留 48 个样本。各列独立取中位数，用舍入前的优化前耗时除以优化后耗时。两批测试的函数不同，加速比不能相乘。

## Local scalar containers without Box / 省去局部标量容器的 Box

[Workload / 压测脚本](local-storage-workload.php) · TPC baseline / 基线 `d68ab4f9` · PHPX `7d07f69` · Linux x86-64 · i7-8700K · PHP 8.5.1 NTS · GCC 11.4 · `-O2`

| Container / 容器 | Box (ms) | Direct / 直接存储 (ms) | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `std::vector<int>` | 14.258 | 3.450 | 4.13× |
| `std::array<int, 64>` | 16.985 | 8.399 | 2.02× |
| `std::map<string, int>` | 20.287 | 9.116 | 2.23× |
| `std::orderedMap<string, int>` | 18.329 | 6.575 | 2.79× |

Each column in the script times 200,000 calls. Each call creates a container, writes one integer, reads it back and returns a scalar. The fixed array also reads the next slot to check zero initialization. It stays on the heap in both builds. Map starts empty, so the earlier optimization for importing a PHP array does not apply. These results measure short-lived containers. A long-lived container pays the Box cost only once.

脚本的每一列计时覆盖 20 万次调用。每次调用都创建一个容器，写入一个整数，读回并返回标量。定长数组还会读取相邻元素，检查其初值为零。两版定长数组都在堆上分配。Map 从空容器开始，不涉及此前针对 PHP 数组导入的优化。这组数据衡量短生命周期容器的收益。长期复用的容器只需支付一次装箱成本。

Compile this file with both revisions using the command above. Run the binaries in ABBA order three times, with the baseline as A. Each process checks all four sums, reports seven rows and discards the first row from the analysis. Each time is the median of 36 samples per build. Ratios use unrounded medians.

使用上面的命令，分别用两个版本编译同一份文件。以基线为 A，按 ABBA 顺序运行三轮。每个进程校验四项累加结果，输出七行计时。统计时去掉每个进程的首行，各版本分别取 36 个样本的中位数。加速比用舍入前的中位数计算。

## Rebinding private containers in loops / 循环中重新绑定局部容器

[Workload / 压测脚本](local-binding-workload.php) · PHPX `7d07f69` · Linux x86-64 · i7-8700K · PHP 8.5.1 NTS · GCC 11.4 · `-O2`

| Loop body / 循环体 | Box (ms) | Local slot / 局部槽位 (ms) | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| `std::vector<int>` + buffer reuse / 复用缓冲区 | 20.729 | 0.481 | 43.11× |
| `std::array<int, 64>` + `unset()` | 23.481 | 10.059 | 2.33× |
| `std::map<string, int>` | 26.524 | 13.325 | 1.99× |
| `std::orderedMap<string, int>` + `if/else` | 25.696 | 10.661 | 2.41× |

The baseline includes the first optimization for locals initialized once at function scope. It still creates a Box on every loop iteration. Each column measures 200,000 iterations inside one function call. Both binaries verify all four sums. The same three ABBA runs and median of 36 samples per build apply here.

基线已包含第一批针对函数顶层单次初始化的优化，循环中仍逐次创建 Box。每列计时覆盖一次函数调用中的 20 万次循环。两版均校验四项累加结果。沿用上面的 ABBA 三轮测试方法，每版取 36 个样本的中位数。

The Vector starts empty and receives one integer per iteration. The compiler can prove that it has a single initialization site, stays private and never exposes capacity. PHPX clears and reuses the buffer while its capacity stays at or below 64 elements. This ratio includes both Box elimination and buffer reuse. Reading capacity or calling `unset()` disables reuse. The other three cases allocate fresh storage each iteration.

Vector 每轮从空容器开始，只写入一个整数。编译器能确认它只有一个初始化位置，未共享，也没有读取容量。容量不超过 64 个元素时，PHPX 清空并复用缓冲区。该项收益同时来自省去 Box 和缓冲区复用。读取容量或执行 `unset()` 会禁用复用。其余三项每轮都会重新分配存储。

## Conditional Box registration / 按需注册 Box

[Workload / 压测脚本](local-lazy-workload.php) · TPC baseline / 基线 `d68ab4f9` + local storage batches 1–2 / 前两批局部存储优化 · PHPX `7d07f69` + `LazyStdContainerSlot` · Linux x86-64 · i7-8700K · PHP 8.5.1 NTS · GCC 11.4 · `-O2`

| Calls that share / 共享比例 | Eager / 立即注册 (ms) | Deferred / 延迟注册 (ms) | Speedup / 加速比 |
| ---: | ---: | ---: | ---: |
| 0% | 16.612 | 7.645 | 2.17× |
| 1% | 16.772 | 7.845 | 2.14× |
| 10% | 16.872 | 8.900 | 1.90× |
| 100% | 20.791 | 19.145 | 1.09× |

Each column in the script times 200,000 calls. Every call creates a small Vector, appends an integer and reads it back. The first N of every 100 calls pass the Vector to a typed function that increments the element. The checksum accounts for every increment. Both builds use the same PHPX headers. The baseline registers a Zend resource on every call. The new build transfers the same C++ allocation to Zend only when the branch runs. Each call allocates fresh storage, so these numbers exclude cross-iteration buffer reuse.

脚本每列计时覆盖 20 万次调用。每次调用都新建一个小 Vector，写入并读回一个整数。每 100 次中的前 N 次将 Vector 传给有类型声明的函数，后者将该元素加一。校验和包含所有增量。两版使用相同的 PHPX 头文件。基线每次都注册 Zend 资源，新版只在进入共享分支时才将已有的 C++ 存储交给 Zend。每次调用都分配新容器，不涉及跨迭代缓冲区复用。

Run the two binaries in ABBA order three times. Exclude the first of seven rows per process and take the median of 36 samples per build. The 100% case still contains a runtime branch. It saves no registrations, and the small difference can vary with the machine and compiler.

两版按 ABBA 顺序运行三轮。每个进程输出七行，舍弃首行，各版取 36 个样本的中位数。100% 这组仍有运行时分支，没有省去任何注册操作，较小的耗时差异可能随机器和编译器变化。

## Bulk Vector operations / Vector 批量操作

[Workload / 压测脚本](bulk-workload.php) · Linux x86-64 · i7-8700K · PHP 8.5.1 NTS · GCC 11.4 · `-O2`

| Operation / 操作 | TypePHP foreach (ms) | Std method / 方法 (ms) | Speedup / 加速比 |
| --- | ---: | ---: | ---: |
| Accumulate integers / 整数求和 | 2.930 | `sum()` 3.209 | 0.91× |
| Append integers / 追加整数 | 11.524 | `appendAll()` 1.880 | 6.13× |

Each sample covers 256 passes over 32,768 integers. Run the same binary three times, drop the first of seven rows per process and take the median of the remaining 18 samples. Both vectors use local C++ storage. Both append loops clear and reuse a destination with sufficient capacity. The script checks the sums and samples the resulting vectors. The generated integer loop uses plain addition. `sum()` checks for overflow on each addition and took about 9.5% longer in this run. The append result compares a range insertion with a loop calling `push()`.

每个样本遍历 32,768 个整数 256 次。同一可执行文件运行三次，每次舍弃七行中的首行，取剩余 18 个样本的中位数。两个 Vector 均使用局部 C++ 存储。两种追加写法都清空并复用容量充足的目标容器。脚本校验求和结果并抽查追加结果。生成的求和循环使用普通整数加法，`sum()` 每次加法都检查溢出，本次耗时增加约 9.5%。追加测试比较批量插入和逐项调用 `push()` 的耗时。
