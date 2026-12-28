# Array slices in callbacks

This PHP 8.4+ workload covers 16 maps, 12 filters, six queries and six
reductions over batches of 64 rows. Cases include positive and negative
bounds, offsets and lengths from the current row or a captured variable,
optional fields, mixed keys and numeric key preservation. Queries reach
the last row or scan the entire batch. Maps and filters accumulate output
counts and checksum the final serialized array. Queries accumulate IDs,
keys or boolean results. Reductions add counts, sums, products, selected
values or matching IDs.

The compiler uses PHPX's `sliceRange` to clamp bounds. Counting needs
only the range length. For packed arrays without holes, integer sums and
products can operate on the range directly, and a literal numeric index
can read a single element of a reindexed slice. A map returning an array
copies the selected entries, keeping string keys and respecting the
`preserve_keys` flag. Sparse offsets count live entries. When a guard
fails, the ordinary callback handles conversions, overflow and diagnostics.

The [runtime test](../../tests/compiler/operator/slice-callbacks.phpt)
checks 49 offset and length combinations on four array shapes against
dynamic calls to `array_slice`. It also covers shared references, integer
overflow, missing fields, short circuits and overloaded reads.
The [compiler test](../../phpunit/src/SliceCallbackTest.php) checks
range use and fallback for computed bounds, dynamic flags and nonempty
defaults.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/slice-callbacks/workload.php -O2 --job 1 --build-dir build/slicecb-before -o slicecb-before
php bin/tpc.php benchmark/slice-callbacks/workload.php -O2 --job 1 --build-dir build/slicecb-after -o slicecb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./slicecb-before ./slicecb-after --workload slice-callbacks --rounds 15 --iterations 15625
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
ldd ./slicecb-before ./slicecb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 38 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.658 for
`mapRecord`. The geometric mean of the time ratios changed from 1.530 to 0.171.

The maximum of the 600 same-round ratios was 0.927. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 37 cases above 1.30, with a maximum of 1.799. The table uses the
15-round comparison against `fad5ae50`. All 72 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapHead | `array_slice($r['items'], 0, 3)` | 143.56 | 40.95 | 84.56 | 1.698 | 0.484 |
| mapTail | `array_slice($r['items'], -2)` | 121.83 | 40.62 | 79.95 | 1.524 | 0.508 |
| mapSkip | `array_slice($r['items'], 1)` | 132.67 | 37.10 | 79.86 | 1.661 | 0.465 |
| mapCut | `array_slice($r['items'], 1, -1)` | 137.23 | 31.87 | 81.57 | 1.682 | 0.391 |
| mapCapture | `array_slice($r['items'], $start, $limit)` | 143.69 | 40.85 | 102.25 | 1.405 | 0.399 |
| mapField | `array_slice($r['items'], $r['offset'], $r['size'])` | 164.29 | 44.60 | 90.54 | 1.815 | 0.493 |
| mapDefault | `array_slice($r['extra'] ?? [], 0, 2)` | 134.91 | 30.93 | 82.41 | 1.637 | 0.375 |
| mapNested | `array_slice($r['meta']['items'], -3, 2)` | 163.46 | 60.01 | 101.68 | 1.608 | 0.590 |
| mapAssoc | `array_slice($r['fields'], 1, 2)` | 163.14 | 67.06 | 115.83 | 1.408 | 0.579 |
| mapKeep | `array_slice($r['fields'], -2, null, true)` | 142.60 | 71.03 | 110.83 | 1.287 | 0.641 |
| mapKeepIds | `array_slice($r['items'], 1, 3, true)` | 148.79 | 47.97 | 91.05 | 1.634 | 0.527 |
| mapCount | `count(array_slice($r['items'], 2, 4))` | 126.32 | 12.49 | 81.11 | 1.557 | 0.154 |
| mapSum | `array_sum(array_slice($r['items'], -3))` | 167.05 | 15.42 | 109.92 | 1.520 | 0.140 |
| mapFirst | `array_slice($r['items'], 1, 2)[0] ?? 0` | 153.33 | 13.61 | 92.96 | 1.649 | 0.146 |
| mapLast | `array_slice($r['items'], -1)[0] ?? 0` | 156.07 | 13.69 | 91.80 | 1.700 | 0.149 |
| mapRecord | `['id' => $r['id'], 'items' => array_slice($r['items'], 0, 2)]` | 213.28 | 90.38 | 137.30 | 1.553 | 0.658 |
| filterRest | `count(array_slice($r['items'], 2)) > 0` | 126.64 | 12.33 | 89.35 | 1.417 | 0.138 |
| filterHead | `count(array_slice($r['items'], 0, 4)) === 4` | 141.43 | 11.22 | 99.12 | 1.427 | 0.113 |
| filterTail | `sizeof(array_slice($r['items'], -2)) < 2` | 150.04 | 10.16 | 94.36 | 1.590 | 0.108 |
| filterCut | `count(array_slice($r['items'], 1, -1)) > 1` | 138.56 | 11.48 | 93.54 | 1.481 | 0.123 |
| filterCapture | `count(array_slice($r['items'], $start, $limit)) === $limit` | 144.17 | 12.14 | 119.13 | 1.210 | 0.102 |
| filterField | `count(array_slice($r['items'], $r['offset'], $r['size'])) > 1` | 179.26 | 21.51 | 102.90 | 1.742 | 0.209 |
| filterAssoc | `count(array_slice($r['fields'], 1, 2, true)) === 2` | 180.96 | 17.20 | 138.11 | 1.310 | 0.125 |
| filterDefault | `count(array_slice($r['extra'] ?? [], 1)) === 0` | 135.94 | 12.43 | 91.33 | 1.488 | 0.136 |
| filterSum | `array_sum(array_slice($r['items'], 0, 2)) > 6` | 172.54 | 10.62 | 109.54 | 1.575 | 0.097 |
| filterProduct | `array_product(array_slice($r['items'], -2)) !== 0` | 171.03 | 18.32 | 120.77 | 1.416 | 0.152 |
| filterBoth | `$r['active'] && count(array_slice($r['items'], 2)) >= 1` | 125.26 | 15.96 | 90.91 | 1.378 | 0.176 |
| filterHas | `isset(array_slice($r['items'], -3)[1])` | 145.39 | 16.29 | 101.75 | 1.429 | 0.160 |
| anyLate | `count(array_slice($r['items'], 6)) > 0 && $k > 0` | 102.59 | 5.63 | 66.46 | 1.544 | 0.085 |
| anyMiss | `array_sum(array_slice($r['items'], -2)) > 200 \|\| $k > 64` | 166.68 | 9.81 | 112.06 | 1.487 | 0.088 |
| allLate | `array_sum(array_slice($r['items'], 0, 2)) < 50 && $k < 64` | 171.20 | 8.56 | 115.61 | 1.481 | 0.074 |
| allFull | `count(array_slice($r['items'], 2, 3)) <= 3 && $k < 64` | 133.81 | 5.46 | 95.46 | 1.402 | 0.057 |
| findLate | `count(array_slice($r['items'], -8)) === 8 && $k > 0` | 136.53 | 8.49 | 97.52 | 1.400 | 0.087 |
| keyMiss | `count(array_slice($r['extra'] ?? [], 7)) > 0 \|\| $k > 64` | 112.72 | 6.19 | 78.46 | 1.437 | 0.079 |
| reduceCount | `$sum + count(array_slice($r['items'], 1))` | 132.82 | 5.10 | 90.54 | 1.467 | 0.056 |
| reduceField | `$sum + count(array_slice($r['items'], $r['offset'], $r['size']))` | 176.60 | 16.82 | 105.46 | 1.675 | 0.159 |
| reduceSum | `$sum + array_sum(array_slice($r['items'], 0, $limit))` | 197.79 | 9.10 | 121.53 | 1.628 | 0.075 |
| reduceProduct | `$sum + array_product(array_slice($r['items'], 1, 2))` | 174.62 | 6.98 | 105.10 | 1.661 | 0.066 |
| reduceLast | `$sum + (array_slice($r['items'], -1)[0] ?? 0)` | 175.73 | 6.81 | 97.96 | 1.794 | 0.069 |
| reduceMatch | `$sum + (count(array_slice($r['items'], 1, 2)) === 2 ? $r['id'] : 0)` | 163.04 | 9.15 | 97.83 | 1.667 | 0.094 |
