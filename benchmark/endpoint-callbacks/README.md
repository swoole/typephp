# First and last array values in callbacks

This PHP 8.5+ workload covers 16 maps, 12 filters, six queries and six
reductions. It includes arrow functions and anonymous functions over
batches of 64 rows. The rows mix lists, sparse integer keys, strings,
empty arrays, null values and missing optional fields. Maps and filters
accumulate result counts and checksum the last serialized result. Queries
and reductions sum the values, keys or flags returned by each batch.

For a stable array source, `array_first` and `array_last` read one live
entry without advancing the PHP cursor. Empty arrays and strict key
filters with no match return null. Guards distinguish these valid nulls
from missing input fields or invalid arguments. Failed guards leave
the original callback available for replay before any user code runs.

The compiler reuses the iteration order and slice bounds from the
[foreach cases](../row-boundaries/README.md). Reversal swaps the requested
end. Reindexing values leaves their order unchanged. Taking the first
or last key of a filtered list stops at the first strict match in the
chosen direction. A packed slice permits a direct read, while holes and
mixed keys require counting live entries. Generated code copies borrowed
values into the output before advancing the outer loop.

The [runtime test](../../tests/compiler/operator/endpoint-callbacks.phpt)
compares results against dynamic calls and checks reference snapshots,
cursor position, typed returns, short circuiting, missing fields, warnings
and ArrayAccess replay. The [compiler test](../../phpunit/src/EndpointCallbackTest.php)
checks that dynamic fields, effectful bounds, loose key filters and
nonempty defaults retain ordinary callback execution.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/endpoint-callbacks/workload.php -O2 --job 1 --build-dir build/endcb-before -o endcb-before
php bin/tpc.php benchmark/endpoint-callbacks/workload.php -O2 --job 1 --build-dir build/endcb-after -o endcb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./endcb-before ./endcb-after --workload endpoint-callbacks --rounds 15 --iterations 15625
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
ldd ./endcb-before ./endcb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 40 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.578 for
`mapRecord`. The geometric mean of the time ratios changed from 1.544 to 0.173.

The highest of 600 same-round ratios was 0.781. A separate five-round
screen with 1,536 batches and the compiler immediately before this
change found 33 cases above 1.30, with a maximum of 2.000. The table
uses the 15-round comparison against `fad5ae50`. The main C++ files for
all 79 previous workloads were byte-identical before and after this change.

| Case | Callback expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapHead | `array_first($r['items'])` | 85.69 | 14.05 | 55.41 | 1.546 | 0.254 |
| mapTail | `array_last($r['items'])` | 83.00 | 14.02 | 53.16 | 1.561 | 0.264 |
| mapNested | `array_last($r['meta']['items'])` | 96.97 | 22.07 | 62.30 | 1.556 | 0.354 |
| mapOptional | `array_first($r['extra'] ?? [])` | 99.37 | 14.74 | 62.69 | 1.585 | 0.235 |
| mapDefault | `array_last($r['extra'] ?? []) ?? 0` | 119.32 | 14.01 | 70.45 | 1.694 | 0.199 |
| mapTyped | `array_first($r['ids'])` | 80.93 | 14.18 | 53.62 | 1.509 | 0.264 |
| mapCheck | `array_last($r['items']) === 2` | 87.15 | 15.16 | 58.55 | 1.488 | 0.259 |
| mapEmpty | `array_first($r['items']) === null` | 89.48 | 13.56 | 57.98 | 1.543 | 0.234 |
| mapPair | `[array_first($r['items']), array_last($r['items'])]` | 185.90 | 57.71 | 106.62 | 1.743 | 0.541 |
| mapRecord | `['id' => $r['id'], 'last' => array_last($r['items'])]` | 149.79 | 58.69 | 101.57 | 1.475 | 0.578 |
| mapSpan | `array_last($r['ids']) - array_first($r['ids'])` | 149.36 | 21.47 | 76.22 | 1.960 | 0.282 |
| mapChoice | `$r['active'] ? array_first($r['items']) : array_last($r['items'])` | 107.00 | 22.17 | 66.36 | 1.612 | 0.334 |
| mapFirstKey | `array_first(array_keys($r['items']))` | 147.17 | 14.58 | 89.02 | 1.653 | 0.164 |
| mapMatch | `array_last(array_keys($r['items'], 2, true))` | 146.36 | 17.55 | 85.99 | 1.702 | 0.204 |
| mapReverse | `array_first(array_reverse($r['items']))` | 157.63 | 14.22 | 98.33 | 1.603 | 0.145 |
| mapSlice | `array_last(array_slice($r['items'], 0, 2))` | 163.86 | 14.81 | 106.43 | 1.540 | 0.139 |
| filterHead | `array_first($r['items']) === 1` | 94.22 | 9.41 | 65.39 | 1.441 | 0.144 |
| filterTail | `array_last($r['items']) !== 2` | 102.41 | 16.02 | 72.63 | 1.410 | 0.221 |
| filterNull | `array_last($r['items']) === null` | 92.48 | 11.06 | 63.54 | 1.455 | 0.174 |
| filterOptional | `array_first($r['extra'] ?? []) !== null` | 112.44 | 12.53 | 75.26 | 1.494 | 0.166 |
| filterNested | `array_last($r['meta']['items']) === 2` | 112.10 | 18.16 | 81.64 | 1.373 | 0.222 |
| filterCapture | `array_first($r['items']) === $target` | 99.35 | 9.42 | 72.82 | 1.364 | 0.129 |
| filterBoth | `array_first($r['items']) === 1 && array_last($r['items']) === 2` | 100.76 | 11.09 | 69.11 | 1.458 | 0.161 |
| filterActive | `$r['active'] && array_last($r['items']) !== null` | 106.64 | 19.04 | 72.59 | 1.469 | 0.262 |
| filterLarge | `array_last($r['ids']) > 31` | 98.14 | 16.82 | 65.86 | 1.490 | 0.255 |
| filterValues | `array_first(array_values($r['items'])) === 1` | 147.27 | 9.14 | 93.95 | 1.567 | 0.097 |
| filterSlice | `array_first(array_slice($r['items'], -2)) === null` | 177.51 | 11.05 | 112.58 | 1.577 | 0.098 |
| filterKeyName | `array_last(array_keys($r['items'])) === 'id'` | 161.08 | 11.71 | 101.30 | 1.590 | 0.116 |
| anyLate | `array_last($r['items']) === 18 && $k > 0` | 93.48 | 8.48 | 67.66 | 1.382 | 0.125 |
| anyMiss | `array_first($r['items']) === 90 \|\| $k > 64` | 95.68 | 8.41 | 70.12 | 1.365 | 0.120 |
| allLate | `array_first($r['items']) !== 17 && $k < 64` | 92.81 | 7.72 | 71.04 | 1.306 | 0.109 |
| allFull | `array_last($r['ids']) > 0 && $k < 64` | 93.96 | 8.45 | 65.55 | 1.433 | 0.129 |
| findLate | `array_last($r['items']) === 18 && $k > 0` | 92.65 | 9.08 | 69.89 | 1.326 | 0.130 |
| keyMiss | `array_last($r['extra'] ?? []) === 90 \|\| $k > 64` | 104.36 | 7.86 | 78.51 | 1.329 | 0.100 |
| reduceHead | `$sum + array_first($r['ids'])` | 107.00 | 6.13 | 61.85 | 1.730 | 0.099 |
| reduceTail | `$sum + array_last($r['ids'])` | 108.12 | 6.61 | 62.61 | 1.727 | 0.105 |
| reduceDefault | `$sum + (array_first($r['items']) ?? 0)` | 125.30 | 6.53 | 67.95 | 1.844 | 0.096 |
| reduceOptional | `$sum + (array_last($r['extra'] ?? []) ?? 0)` | 130.16 | 6.35 | 77.59 | 1.677 | 0.082 |
| reduceSlice | `$sum + (array_first(array_slice($r['ids'], 1)) ?? 0)` | 201.67 | 9.57 | 109.64 | 1.839 | 0.087 |
| reduceMatch | `$sum + (array_last($r['items']) === 2 ? $r['id'] : 0)` | 122.55 | 11.53 | 75.06 | 1.633 | 0.154 |
