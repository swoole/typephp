# Array chunks, padding and paired columns in foreach loops

The 40 cases use the input distribution of [array-shapes](../array-shapes/README.md)
with ordinary foreach loops. Sixteen append complete arrays, sixteen
accumulate counts, and eight check a single offset using `isset` or `??`.
The workload includes missing and nested fields, mixed keys, left and
right padding, and duplicate column names. A checksum combines the sum
from every batch and a CRC of the last serialized output array.

## Implementation

The compiler reuses the array callback writers for plain row sources
and literal options. It binds each input before entering the writer to
avoid shadowing a PHP local. If a guard fails, the ordinary call reads
and snapshots its arguments in order. Only an explicit `?? []` makes
a missing input field silent.

Counts can skip constructing chunked and padded arrays. The count of
combined keys still accounts for duplicates after Zend converts numeric
strings. An `isset` probe can test the number of chunks because an
existing chunk is always non-null. For padding, a lookup reads the
original key when no padding is required. For a padded dense list it
selects the appropriate element or the fill value. Other layouts can
fall back to PHP. A lookup on `array_combine` scans both inputs in
iteration order and keeps the last matching value. Even after a match,
a later key may require a conversion and ordinary evaluation.

The [runtime test](../../tests/compiler/operator/row-shapes.phpt)
covers reference lifetimes, sparse inputs, key collisions, overloaded
offsets, nulls, unequal lengths and late object conversions. The
[compiler test](../../phpunit/src/RowShapeTest.php) checks projections,
direct reads and fallback for dynamic and invalid options.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX
for both programs. Follow the serial build
and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-shapes/workload.php -O2 --job 1 --build-dir build/rshape-before -o rshape-before
php bin/tpc.php benchmark/row-shapes/workload.php -O2 --job 1 --build-dir build/rshape-after -o rshape-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./rshape-before ./rshape-after --workload row-shapes --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches of 64 rows after 128 warm-up batches, or 1,000,000 timed rows
per case. The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Build checks

For the local run, the CLI reported `PHP_DEBUG=0` and `Debug Build => no`.
The matching PHP 8.5 package's `php-config8.5` records `-g -O2` for C and
C++. The `-g` option requests symbols. The installed SDK defines
`ZEND_DEBUG` as 0. Both benchmark executables resolved the same
`libphp.so` and `libphpx.so` with `ldd`.

The PHPX CMake build used Release. The original 61 compile commands and
44 commands from the final rebuild used `-O2 -DNDEBUG`. The final
rebuild used PHPX [`874acd0`](https://github.com/swoole/phpx/commit/874acd0857b82d27a463f2506e521de4619f75f0)
with the two regex helper changes from
[row-regex](../row-regex/README.md) and [regex-callbacks](../regex-callbacks/README.md).
Each TypePHP build emitted six `g++ -c`
commands with `-O2`, no debug flag and no overriding optimization level.
The PHP compiler driver only builds the executables. Timing takes place
inside each workload.

```sh
php -n -r 'var_dump(PHP_DEBUG, PHP_VERSION);'
php -n -i | grep 'Debug Build'
php-config --configure-options
ldd ./rshape-before ./rshape-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 18 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.944 for
`copyColumns`. The geometric mean of the time ratios changed from 1.303 to 0.461.

The geometric means relative to Zend were 0.812 for 16 retained arrays,
0.314 for 16 counts and 0.320 for 8 individual key probes. Compared with
the baseline, 39 medians decreased. The remaining case, `copyColumns`,
took 101.92 ms instead of 101.28 ms, a 0.6% increase.

The initial five-round screen used 1,536 batches and the compiler just
before this change. Twenty-three cases exceeded 1.30 times Zend and the
highest ratio was 2.379 for `copyNested`. Reusing the array writers and
counts alone left four slow offset reads, with `padValue` at 2.266. The
final version probes those offsets directly. Both screening runs are
separate from the 15-round results below.

Six of 600 same-round comparisons exceeded 1.30. The largest ratio was
1.698 for `copyFlip` in round 6. The maximum median of paired ratios
was 0.948 for `copyKeys`. The table includes all 15 rounds.

A separate check interleaved TypePHP and Zend in five segments of
3,125 batches per engine per round, alternating the starting engine.
All checksums agreed for equal batch counts. Over five rounds, the
largest ratio of medians after summing the segments was 0.889 for
`copyPadKeys`. None of the 200 same-round comparisons exceeded 1.30.
The largest ratio was 1.232 for `copyLeft` in round 3.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copyChunk | `array_chunk($r['items'], 2)` | 169.94 | 119.73 | 155.31 | 1.094 | 0.771 |
| copyPage | `array_chunk($r['meta']['items'], 3)` | 188.04 | 117.24 | 158.95 | 1.183 | 0.738 |
| copyKeep | `array_chunk($r['fields'], 2, true)` | 211.55 | 150.22 | 195.32 | 1.083 | 0.769 |
| copyReset | `array_chunk($r['fields'], 3, false)` | 203.11 | 126.83 | 179.49 | 1.132 | 0.707 |
| copyOptional | `array_chunk($r['extra'] ?? [], 4)` | 120.10 | 80.12 | 103.82 | 1.157 | 0.772 |
| copyPad | `array_pad($r['items'], 4, 0)` | 89.74 | 56.37 | 63.36 | 1.416 | 0.890 |
| copyLeft | `array_pad($r['items'], -5, null)` | 105.30 | 62.69 | 71.84 | 1.466 | 0.873 |
| copyNested | `array_pad($r['meta']['items'], 3, -1)` | 98.14 | 49.42 | 72.03 | 1.363 | 0.686 |
| copyMissing | `array_pad($r['extra'] ?? [], 2, '')` | 103.24 | 50.18 | 70.91 | 1.456 | 0.708 |
| copyPadKeys | `array_pad($r['fields'], 6, false)` | 148.89 | 104.07 | 122.79 | 1.213 | 0.848 |
| copyColumns | `array_combine($columns, $r['values'])` | 101.28 | 101.92 | 107.97 | 0.938 | 0.944 |
| copyCombine | `array_combine($r['keys'], $r['values'])` | 122.03 | 111.29 | 124.75 | 0.978 | 0.892 |
| copyZip | `array_combine($r['meta']['keys'], $r['meta']['values'])` | 201.32 | 124.18 | 156.53 | 1.286 | 0.793 |
| copyFlip | `array_combine($r['items'], $r['items'])` | 114.73 | 99.00 | 107.86 | 1.064 | 0.918 |
| copyKeys | `array_combine($r['keys'], $r['fields'])` | 176.52 | 116.52 | 124.00 | 1.424 | 0.940 |
| copyExtra | `array_combine($r['extra'] ?? [], $r['extra'] ?? [])` | 139.72 | 78.54 | 96.31 | 1.451 | 0.816 |
| sizeChunk | `count(array_chunk($r['items'], 2))` | 177.22 | 14.93 | 139.78 | 1.268 | 0.107 |
| sizePage | `count(array_chunk($r['meta']['items'], 3))` | 183.53 | 20.23 | 144.47 | 1.270 | 0.140 |
| sizeKeep | `count(array_chunk($r['fields'], 2, true))` | 209.91 | 19.98 | 174.83 | 1.201 | 0.114 |
| sizeReset | `count(array_chunk($r['fields'], 3, false))` | 197.35 | 19.69 | 163.83 | 1.205 | 0.120 |
| sizeOptional | `count(array_chunk($r['extra'] ?? [], 4))` | 121.68 | 17.10 | 90.33 | 1.347 | 0.189 |
| sizePad | `count(array_pad($r['items'], 4, 0))` | 90.66 | 16.02 | 56.62 | 1.601 | 0.283 |
| sizeLeft | `count(array_pad($r['items'], -5, null))` | 99.38 | 15.18 | 61.26 | 1.622 | 0.248 |
| sizeNested | `count(array_pad($r['meta']['items'], 3, -1))` | 93.84 | 19.48 | 59.96 | 1.565 | 0.325 |
| sizeMissing | `count(array_pad($r['extra'] ?? [], 2, ''))` | 97.62 | 14.66 | 63.48 | 1.538 | 0.231 |
| sizePadKeys | `count(array_pad($r['fields'], 6, false))` | 141.16 | 18.41 | 109.42 | 1.290 | 0.168 |
| sizeColumns | `count(array_combine($columns, $r['values']))` | 112.74 | 74.63 | 94.44 | 1.194 | 0.790 |
| sizeCombine | `count(array_combine($r['keys'], $r['values']))` | 128.19 | 88.08 | 112.23 | 1.142 | 0.785 |
| sizeZip | `count(array_combine($r['meta']['keys'], $r['meta']['values']))` | 198.66 | 99.03 | 135.86 | 1.462 | 0.729 |
| sizeFlip | `count(array_combine($r['items'], $r['items']))` | 120.67 | 81.43 | 97.39 | 1.239 | 0.836 |
| sizeKeys | `count(array_combine($r['keys'], $r['fields']))` | 187.87 | 96.23 | 110.73 | 1.697 | 0.869 |
| sizeExtra | `count(array_combine($r['extra'] ?? [], $r['extra'] ?? []))` | 133.44 | 69.31 | 87.80 | 1.520 | 0.789 |
| hasPage | `isset(array_chunk($r['items'], 2)[1])` | 183.69 | 18.94 | 160.08 | 1.147 | 0.118 |
| hasLast | `isset(array_chunk($r['extra'] ?? [], 3)[0])` | 137.17 | 17.77 | 107.24 | 1.279 | 0.166 |
| hasPad | `isset(array_pad($r['items'], -4, null)[0])` | 112.51 | 15.12 | 75.47 | 1.491 | 0.200 |
| padValue | `array_pad($r['items'], 4, -1)[3] ?? 0` | 127.44 | 37.43 | 72.09 | 1.768 | 0.519 |
| hasName | `isset(array_combine($r['keys'], $r['values'])['name'])` | 150.07 | 51.15 | 126.57 | 1.186 | 0.404 |
| columnValue | `array_combine($columns, $r['values'])['id'] ?? 0` | 144.72 | 55.36 | 113.78 | 1.272 | 0.487 |
| rankValue | `array_combine($r['keys'], $r['values'])['rank'] ?? -1` | 171.01 | 68.59 | 129.69 | 1.319 | 0.529 |
| duplicate | `array_combine($r['keys'], $r['values'])[7] ?? 0` | 165.57 | 64.10 | 124.04 | 1.335 | 0.517 |
