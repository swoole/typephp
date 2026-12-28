# Two-array builtins in foreach loops

This workload measures 40 ordinary loops over batches of 64 rows. Fourteen
append complete arrays, 14 add result counts, eight use `??` and four use
`isset`. The rows include lists, sparse and mixed keys, nested fields, null
values and absent optional arrays. The copy cases accumulate batch sizes
and checksum the final serialized output. The other cases accumulate the
values they read.

For stable local arrays and literal field paths, the compiler checks the
two operands in order. It reuses the key membership checks from the
[callback workload](../key-set-callbacks/README.md) for intersections and
differences. Full merges use the PHPX pair helper. Replacements duplicate
the first array and update the copy with the second.

Counting skips the output allocation. The loop scans keys in the smaller
table and adjusts the count for collisions. Numeric keys never collide
when merging. A literal key with `isset` or `??` can be read directly.
A selected value is copied before the previous result is released.

If a probe fails, the original builtin receives owned operands in source
order. Missing inputs still produce diagnostics unless the expression
supplies a default. Dynamic keys and effectful operands use ordinary
evaluation where needed.

The [runtime test](../../tests/compiler/operator/row-array-pairs.phpt)
checks 64 array pairs against dynamic calls, plus references, reentrant
reads, absent fields, nulls, invalid operands and warnings. The
[compiler test](../../phpunit/src/RowArrayPairTest.php) checks generated
loops and the handling of dynamic keys and nonempty defaults.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-array-pairs/workload.php -O2 --job 1 --build-dir build/rowpair-before -o rowpair-before
php bin/tpc.php benchmark/row-array-pairs/workload.php -O2 --job 1 --build-dir build/rowpair-after -o rowpair-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./rowpair-before ./rowpair-after --workload row-array-pairs --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches (1,000,000 input rows per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Build checks

For the local run, the CLI reported `PHP_DEBUG=0` and `Debug Build => no`.
The matching PHP 8.5 package's `php-config8.5` records `-g -O2` for C and
C++. The `-g` option requests symbols. The installed SDK defines
`ZEND_DEBUG` as 0. Both benchmark executables resolved the same
`libphp.so` and `libphpx.so` with `ldd`.

The PHPX CMake build used Release. All 61 compile commands in the verbose
log used `-O2 -DNDEBUG`. The two TypePHP builds each emitted six `g++ -c`
commands with `-O2`, no debug flag and no overriding optimization level.
The PHP compiler driver only builds the executables. Timing takes place
inside each workload.

```sh
php -n -r 'var_dump(PHP_DEBUG, PHP_VERSION);'
php -n -i | grep 'Debug Build'
php-config --configure-options
ldd ./rowpair-before ./rowpair-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 21 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.893 for
`copyReplace`. The geometric mean of the time ratios changed from 1.222 to 0.455.

The maximum of the 600 same-round ratios was 1.106. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 19 cases above 1.30, with a maximum of 1.803. The table uses the
15-round comparison against `fad5ae50`. All 76 earlier workloads produced
byte-identical main C++ files before and after this change.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copyCommon | `array_intersect_key($r['fields'], $r['patch'])` | 70.94 | 62.60 | 95.52 | 0.743 | 0.655 |
| copyOther | `array_diff_key($r['fields'], $r['patch'])` | 135.04 | 74.66 | 103.43 | 1.306 | 0.722 |
| copyKeep | `array_intersect_key($r['fields'], $allow)` | 57.91 | 52.98 | 84.81 | 0.683 | 0.625 |
| copyDrop | `array_diff_key($r, $hidden)` | 151.10 | 100.85 | 127.28 | 1.187 | 0.792 |
| copyList | `array_intersect_key($r['items'], $r['more'])` | 68.06 | 61.69 | 98.05 | 0.694 | 0.629 |
| copyTail | `array_diff_key($r['items'], $r['more'])` | 129.40 | 59.97 | 87.07 | 1.486 | 0.689 |
| copyMissing | `array_diff_key($r['patch'], $r['fields'])` | 164.35 | 97.65 | 122.13 | 1.346 | 0.800 |
| copyRow | `array_intersect_key($r, $allow)` | 76.45 | 81.24 | 109.34 | 0.699 | 0.743 |
| copyNested | `array_intersect_key($r['meta']['fields'], $r['patch'])` | 172.07 | 68.21 | 104.93 | 1.640 | 0.650 |
| copyExtra | `array_diff_key(($r['extra'] ?? []), $allow)` | 126.93 | 54.60 | 89.58 | 1.417 | 0.609 |
| copyMerge | `array_merge($r['fields'], $r['patch'])` | 124.05 | 101.18 | 116.94 | 1.061 | 0.865 |
| copyReplace | `array_replace($r['fields'], $r['patch'])` | 126.96 | 106.55 | 119.31 | 1.064 | 0.893 |
| copyAppend | `array_merge($r['items'], $r['more'])` | 78.99 | 63.28 | 73.71 | 1.072 | 0.859 |
| copyUpdate | `array_replace($r['items'], $r['more'])` | 95.68 | 72.74 | 89.07 | 1.074 | 0.817 |
| countCommon | `count(array_intersect_key($r['fields'], $r['patch']))` | 94.18 | 34.87 | 84.34 | 1.117 | 0.413 |
| countOther | `count(array_diff_key($r['fields'], $r['patch']))` | 144.60 | 33.33 | 92.57 | 1.562 | 0.360 |
| countKeep | `count(array_intersect_key($r['fields'], $allow))` | 69.15 | 28.63 | 73.25 | 0.944 | 0.391 |
| countDrop | `count(array_diff_key($r, $hidden))` | 144.97 | 32.15 | 113.43 | 1.278 | 0.283 |
| countList | `count(array_intersect_key($r['items'], $r['more']))` | 85.90 | 26.24 | 84.92 | 1.011 | 0.309 |
| countTail | `count(array_diff_key($r['items'], $r['more']))` | 126.25 | 26.00 | 75.41 | 1.674 | 0.345 |
| countMissing | `count(array_diff_key($r['patch'], $r['fields']))` | 165.15 | 35.20 | 114.13 | 1.447 | 0.308 |
| countRow | `count(array_intersect_key($r, $allow))` | 82.44 | 34.63 | 102.50 | 0.804 | 0.338 |
| countNested | `count(array_intersect_key($r['meta']['fields'], $r['patch']))` | 163.34 | 38.31 | 100.91 | 1.619 | 0.380 |
| countExtra | `count(array_diff_key(($r['extra'] ?? []), $allow))` | 120.85 | 23.66 | 81.90 | 1.476 | 0.289 |
| countMerge | `count(array_merge($r['fields'], $r['patch']))` | 128.75 | 29.95 | 107.40 | 1.199 | 0.279 |
| countReplace | `count(array_replace($r['fields'], $r['patch']))` | 129.24 | 33.08 | 105.64 | 1.223 | 0.313 |
| countAppend | `count(array_merge($r['items'], $r['more']))` | 88.97 | 20.69 | 63.02 | 1.412 | 0.328 |
| countUpdate | `count(array_replace($r['items'], $r['more']))` | 102.19 | 26.36 | 76.36 | 1.338 | 0.345 |
| readCommon | `array_intersect_key($r['fields'], $r['patch'])['id'] ?? 0` | 129.73 | 54.38 | 98.98 | 1.311 | 0.549 |
| readOther | `array_diff_key($r['fields'], $r['patch'])['name'] ?? 0` | 190.92 | 51.87 | 104.66 | 1.824 | 0.496 |
| readKeep | `array_intersect_key($r['fields'], $allow)['id'] ?? 0` | 114.89 | 50.43 | 86.73 | 1.325 | 0.581 |
| readList | `array_intersect_key($r['items'], $r['more'])[1] ?? 0` | 120.78 | 41.77 | 99.88 | 1.209 | 0.418 |
| readTail | `array_diff_key($r['items'], $r['more'])[2] ?? 0` | 157.75 | 39.28 | 90.05 | 1.752 | 0.436 |
| readMissing | `array_diff_key($r['patch'], $r['fields'])['id'] ?? 0` | 199.69 | 52.36 | 128.40 | 1.555 | 0.408 |
| readMerge | `array_merge($r['fields'], $r['patch'])['id'] ?? 0` | 174.12 | 45.75 | 123.42 | 1.411 | 0.371 |
| readReplace | `array_replace($r['fields'], $r['patch'])[4] ?? 0` | 169.07 | 43.52 | 126.88 | 1.333 | 0.343 |
| hasCommon | `isset(array_intersect_key($r['fields'], $r['patch'])['id'])` | 114.55 | 35.52 | 98.84 | 1.159 | 0.359 |
| hasOther | `isset(array_diff_key($r['fields'], $r['patch'])['name'])` | 167.32 | 33.37 | 106.89 | 1.565 | 0.312 |
| hasList | `isset(array_intersect_key($r['items'], $r['more'])[2])` | 93.49 | 21.67 | 103.96 | 0.899 | 0.208 |
| hasTail | `isset(array_diff_key($r['items'], $r['more'])[3])` | 139.82 | 21.78 | 93.25 | 1.499 | 0.234 |
