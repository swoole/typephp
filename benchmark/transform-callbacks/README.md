# Array keys, values and reversal in callbacks

This PHP 8.4+ workload covers 16 maps, 12 filters, six queries and six
reductions over batches of 64 rows. Cases include lists, sparse and
mixed keys, optional fields, strict key filtering and indexed reads.
Queries reach the last row or scan the whole batch. Maps and filters
accumulate result counts and checksum the final serialized array.
Queries accumulate IDs, keys or boolean results. Reductions sum counts,
selected elements or matching IDs.

Maps returning all keys or values use PHPX. Reversals share the range
copy used for slices, traversing entries in reverse order. Numeric keys
are reindexed unless preservation is enabled. String keys always survive.
Counting an unfiltered result needs only the input size. For a strict
literal filter, the compiler counts matching values without building
a list of keys. A single indexed read can stop at the requested entry.
When numeric keys are reindexed by `array_reverse`, only numeric entries
advance the requested position.

The [runtime test](../../tests/compiler/operator/transform-callbacks.phpt)
compares arrays and selected entries with dynamic calls. It also checks
reference sharing, short circuits, overloaded reads, missing fields
and out-of-range warnings. The [compiler test](../../phpunit/src/TransformCallbackTest.php)
checks direct calls, reverse iteration, strict comparisons and fallback
for loose comparisons or a dynamic key preservation flag.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/transform-callbacks/workload.php -O2 --job 1 --build-dir build/transformcb-before -o transformcb-before
php bin/tpc.php benchmark/transform-callbacks/workload.php -O2 --job 1 --build-dir build/transformcb-after -o transformcb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./transformcb-before ./transformcb-after --workload transform-callbacks --rounds 15 --iterations 15625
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
ldd ./transformcb-before ./transformcb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 40 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.848 for
`mapPair`. The geometric mean of the time ratios changed from 1.561 to 0.227.

The maximum of the 600 same-round ratios was 0.955. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 39 cases above 1.30, with a maximum of 1.883. The table uses the
15-round comparison against `fad5ae50`. All 73 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapKeys | `array_keys($r['fields'])` | 140.96 | 57.26 | 80.92 | 1.742 | 0.708 |
| mapValues | `array_values($r['fields'])` | 115.78 | 52.36 | 74.10 | 1.563 | 0.707 |
| mapReverse | `array_reverse($r['items'])` | 136.13 | 40.80 | 80.70 | 1.687 | 0.506 |
| mapKeep | `array_reverse($r['fields'], true)` | 163.44 | 64.34 | 101.35 | 1.613 | 0.635 |
| mapMixed | `array_reverse($r['fields'])` | 156.01 | 59.60 | 95.15 | 1.640 | 0.626 |
| mapList | `array_values($r['items'])` | 87.71 | 27.48 | 53.56 | 1.638 | 0.513 |
| mapDefault | `array_keys($r['extra'] ?? [])` | 134.34 | 37.68 | 81.25 | 1.653 | 0.464 |
| mapNested | `array_values($r['meta']['fields'])` | 140.10 | 53.79 | 85.18 | 1.645 | 0.631 |
| mapIndexes | `array_keys($r['items'])` | 133.87 | 50.92 | 75.40 | 1.776 | 0.675 |
| mapMatch | `array_keys($r['fields'], 1, true)` | 136.53 | 45.21 | 86.72 | 1.574 | 0.521 |
| mapPair | `[array_keys($r['fields']), array_values($r['fields'])]` | 279.47 | 135.57 | 159.84 | 1.748 | 0.848 |
| mapRecord | `['id' => $r['id'], 'values' => array_values($r['fields'])]` | 205.42 | 97.09 | 126.04 | 1.630 | 0.770 |
| mapFirstKey | `array_keys($r['fields'])[0] ?? null` | 160.08 | 19.37 | 93.99 | 1.703 | 0.206 |
| mapSecond | `array_values($r['fields'])[1] ?? 0` | 150.76 | 21.33 | 86.73 | 1.738 | 0.246 |
| mapLast | `array_reverse($r['items'])[0] ?? 0` | 157.18 | 17.45 | 89.22 | 1.762 | 0.196 |
| mapCount | `count(array_keys($r['fields'], 0, true))` | 131.08 | 18.59 | 83.95 | 1.561 | 0.221 |
| filterKeys | `count(array_keys($r['fields'])) > 2` | 138.73 | 17.94 | 94.54 | 1.467 | 0.190 |
| filterValues | `count(array_values($r['fields'])) === 1` | 128.01 | 14.73 | 84.72 | 1.511 | 0.174 |
| filterReverse | `count(array_reverse($r['items'])) >= 4` | 135.64 | 14.38 | 90.11 | 1.505 | 0.160 |
| filterMatch | `count(array_keys($r['fields'], 1, true)) > 0` | 146.66 | 22.15 | 104.55 | 1.403 | 0.212 |
| filterNull | `count(array_keys($r['fields'], null, true)) !== 0` | 133.32 | 16.27 | 88.11 | 1.513 | 0.185 |
| filterDefault | `count(array_values($r['extra'] ?? [])) === 0` | 128.43 | 13.24 | 85.88 | 1.495 | 0.154 |
| filterIndex | `isset(array_keys($r['fields'])[2])` | 148.35 | 18.44 | 101.79 | 1.457 | 0.181 |
| filterSecond | `isset(array_values($r['fields'])[1])` | 141.56 | 21.18 | 94.53 | 1.497 | 0.224 |
| filterFirst | `array_keys($r['fields'])[0] === 'id'` | 150.57 | 15.00 | 97.75 | 1.540 | 0.153 |
| filterTail | `isset(array_reverse($r['items'])[1])` | 143.75 | 17.51 | 97.00 | 1.482 | 0.181 |
| filterBoth | `$r['active'] && count(array_keys($r['fields'])) > 1` | 132.45 | 21.89 | 96.70 | 1.370 | 0.226 |
| filterCompare | `count(array_keys($r['fields'])) === count(array_values($r['items']))` | 193.19 | 19.22 | 116.51 | 1.658 | 0.165 |
| anyLate | `array_keys($r['fields'])[0] === 'final' && $k > 0` | 151.01 | 10.27 | 101.89 | 1.482 | 0.101 |
| anyMiss | `count(array_values($r['fields'])) > 20 \|\| $k > 64` | 127.36 | 12.65 | 88.94 | 1.432 | 0.142 |
| allLate | `count(array_keys($r['fields'], 1, true)) < 5 && $k < 64` | 146.14 | 12.39 | 110.95 | 1.317 | 0.112 |
| allFull | `isset(array_keys($r['fields'])[0]) && $k < 64` | 145.78 | 10.06 | 104.88 | 1.390 | 0.096 |
| findLate | `count(array_reverse($r['items'])) === 8 && $k > 0` | 134.30 | 7.92 | 92.90 | 1.446 | 0.085 |
| keyMiss | `count(array_keys($r['extra'] ?? [])) > 10 \|\| $k > 64` | 134.42 | 8.07 | 94.99 | 1.415 | 0.085 |
| reduceKeys | `$sum + count(array_keys($r['fields']))` | 137.74 | 11.12 | 96.90 | 1.422 | 0.115 |
| reduceValues | `$sum + count(array_values($r['extra'] ?? []))` | 124.10 | 6.26 | 85.44 | 1.452 | 0.073 |
| reduceMatch | `$sum + count(array_keys($r['fields'], 1, true))` | 146.59 | 13.61 | 108.09 | 1.356 | 0.126 |
| reduceFirst | `$sum + (array_values($r['fields'])[0] ?? 0)` | 171.24 | 10.81 | 95.05 | 1.802 | 0.114 |
| reduceLast | `$sum + (array_reverse($r['items'])[0] ?? 0)` | 185.02 | 7.69 | 98.54 | 1.878 | 0.078 |
| reduceSelected | `$sum + (isset(array_values($r['fields'])[2]) ? $r['id'] : 0)` | 172.26 | 15.40 | 99.75 | 1.727 | 0.154 |
