# Integer aggregates in callbacks

This PHP 8.4+ workload covers 16 maps, 12 filters, six queries and six
reductions. Each batch contains 64 rows with short lists of signed
integers, nested fields, weights and optional lists. Cases include
weighted sums, ranges, products, extrema, absolute values and predicates
with captured thresholds. Queries reach the last row or scan the entire
batch. Maps and filters accumulate result counts and checksum the final
serialized array. Queries accumulate IDs, keys or boolean results.
Reductions add aggregate values or matching IDs.

The compiler shares the integer loop used for ordinary row expressions
with callbacks. It can read `array_sum`, `array_product`, `min` and `max`
from a list, including optional fields with an empty array default.
For `array_sum(array_map('abs', ...))` it takes each absolute value inside
the loop. The generated code calls the ordinary callback if it encounters
a non-integer, arithmetic overflow or an empty list for an extremum.
It checks each operand before combining multiple aggregates.

The [runtime test](../../tests/compiler/operator/aggregate-callbacks.phpt)
covers sparse lists, references, integer limits, mixed types, missing
fields, overloaded offsets, short circuits, warnings and empty arrays.
The [compiler test](../../phpunit/src/AggregateCallbackTest.php) checks
the overflow and empty-list guards, captures and ordinary execution for
computed arguments or nonempty defaults.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/aggregate-callbacks/workload.php -O2 --job 1 --build-dir build/aggcb-before -o aggcb-before
php bin/tpc.php benchmark/aggregate-callbacks/workload.php -O2 --job 1 --build-dir build/aggcb-after -o aggcb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./aggcb-before ./aggcb-after --workload aggregate-callbacks --rounds 15 --iterations 15625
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
ldd ./aggcb-before ./aggcb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 38 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.535 for
`mapRecord`. The geometric mean of the time ratios changed from 1.486 to 0.187.

The maximum of the 600 same-round ratios was 0.669. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 39 cases above 1.30, with a maximum of 1.935. The table uses the
15-round comparison against `fad5ae50`. All 70 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapSum | `array_sum($r['scores'])` | 103.06 | 16.89 | 68.19 | 1.511 | 0.248 |
| mapMin | `min($r['scores'])` | 112.28 | 18.13 | 77.85 | 1.442 | 0.233 |
| mapMax | `max($r['scores'])` | 119.67 | 17.16 | 73.52 | 1.628 | 0.233 |
| mapProduct | `array_product($r['scores'])` | 105.04 | 17.63 | 67.18 | 1.564 | 0.262 |
| mapNested | `array_sum($r['meta']['scores'])` | 113.56 | 21.71 | 77.62 | 1.463 | 0.280 |
| mapExtra | `array_sum($r['extra'] ?? [])` | 99.60 | 15.33 | 69.96 | 1.424 | 0.219 |
| mapScale | `array_product($r['extra'] ?? [])` | 107.27 | 15.42 | 71.22 | 1.506 | 0.216 |
| mapRange | `max($r['scores']) - min($r['scores'])` | 199.51 | 26.59 | 111.63 | 1.787 | 0.238 |
| mapWeighted | `array_sum($r['scores']) * $r['weight']` | 138.22 | 21.19 | 73.88 | 1.871 | 0.287 |
| mapBonus | `array_sum($r['scores']) + $bonus` | 111.86 | 18.30 | 73.63 | 1.519 | 0.249 |
| mapCheck | `array_sum($r['scores']) > 10` | 101.00 | 16.91 | 65.57 | 1.540 | 0.258 |
| mapBound | `min($limit, max($r['scores']))` | 146.07 | 17.56 | 99.34 | 1.470 | 0.177 |
| mapPair | `[min($r['scores']), max($r['scores'])]` | 237.32 | 59.20 | 142.87 | 1.661 | 0.414 |
| mapRecord | `['id' => $r['id'], 'sum' => array_sum($r['scores'])]` | 162.04 | 62.49 | 116.79 | 1.387 | 0.535 |
| mapTotal | `array_sum($r['scores']) + array_sum($r['extra'] ?? [])` | 193.09 | 26.92 | 103.42 | 1.867 | 0.260 |
| mapAbsolute | `array_sum(array_map('abs', $r['scores']))` | 275.06 | 18.77 | 205.15 | 1.341 | 0.091 |
| filterSum | `array_sum($r['scores']) > 10` | 118.39 | 15.58 | 73.27 | 1.616 | 0.213 |
| filterMin | `min($r['scores']) >= 0` | 123.87 | 20.43 | 89.90 | 1.378 | 0.227 |
| filterMax | `max($r['scores']) > $limit` | 126.71 | 16.20 | 96.40 | 1.314 | 0.168 |
| filterProduct | `array_product($r['scores']) !== 0` | 110.38 | 19.98 | 81.77 | 1.350 | 0.244 |
| filterExtra | `array_sum($r['extra'] ?? []) === 0` | 113.18 | 15.36 | 82.36 | 1.374 | 0.186 |
| filterScale | `array_product($r['extra'] ?? []) > 1` | 113.45 | 12.84 | 78.83 | 1.439 | 0.163 |
| filterNested | `min($r['meta']['scores']) < 3` | 139.36 | 23.55 | 99.87 | 1.395 | 0.236 |
| filterCount | `array_sum($r['scores']) > count($r['scores'])` | 132.98 | 24.99 | 87.98 | 1.511 | 0.284 |
| filterEqual | `max($r['scores']) === min($r['scores'])` | 180.58 | 24.62 | 124.85 | 1.446 | 0.197 |
| filterActive | `$r['active'] && array_sum($r['scores']) >= $limit` | 118.35 | 20.17 | 89.62 | 1.321 | 0.225 |
| filterBoth | `min($r['scores']) > 0 && max($r['scores']) < 8` | 161.26 | 21.68 | 109.92 | 1.467 | 0.197 |
| filterAbsolute | `array_sum(array_map('abs', $r['scores'])) > 12` | 279.64 | 15.54 | 215.66 | 1.297 | 0.072 |
| anyLate | `array_sum($r['scores']) > 50 && $k > 0` | 106.07 | 10.28 | 75.81 | 1.399 | 0.136 |
| anyMiss | `max($r['scores']) > 100 \|\| $k >= 64` | 119.89 | 10.81 | 89.48 | 1.340 | 0.121 |
| allLate | `min($r['scores']) < 20 && $k < 64` | 118.21 | 10.95 | 95.41 | 1.239 | 0.115 |
| allFull | `array_product($r['scores']) < 100000 && $k < 64` | 105.80 | 10.58 | 77.98 | 1.357 | 0.136 |
| findLate | `max($r['scores']) >= 30 && $k >= 0` | 122.40 | 14.28 | 88.80 | 1.378 | 0.161 |
| keyMiss | `array_sum($r['extra'] ?? []) > 40 \|\| $k > 64` | 110.84 | 8.59 | 81.77 | 1.356 | 0.105 |
| reduceSum | `$sum + array_sum($r['scores'])` | 119.77 | 9.29 | 72.80 | 1.645 | 0.128 |
| reduceProduct | `$sum + array_product($r['scores'])` | 121.74 | 9.00 | 74.28 | 1.639 | 0.121 |
| reduceMin | `$sum + min($r['scores'])` | 138.83 | 9.38 | 90.98 | 1.526 | 0.103 |
| reduceMax | `$sum + max($r['scores'])` | 129.89 | 8.76 | 82.56 | 1.573 | 0.106 |
| reduceRange | `$sum + (max($r['scores']) - min($r['scores']))` | 217.12 | 18.64 | 126.68 | 1.714 | 0.147 |
| reduceMatch | `$sum + (array_sum($r['scores']) > $limit ? $r['id'] : 0)` | 149.83 | 13.66 | 89.58 | 1.673 | 0.152 |
