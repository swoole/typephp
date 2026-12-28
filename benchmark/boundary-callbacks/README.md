# First and last array keys in callbacks

This PHP 8.4+ workload covers 16 maps, 12 filters, six queries and six
reductions over batches of 64 rows. Arrays include strings, integers,
negative and sparse keys, numeric strings with leading zeroes, null
values and empty arrays. Direct key reads can return null. Indexed
reads use nonempty arrays to keep PHP 8.5 null-offset diagnostics out
of the timing loop. Queries reach the last row or scan the entire batch.
Maps and filters accumulate output counts and checksum the final
serialized array. Queries accumulate IDs, keys or boolean results.
Reductions add numeric keys, values or matching IDs.

The compiler reads the first or last key in iteration order, skipping
holes without moving the internal array pointer. A borrowed string key
stays valid through the comparison, lookup or copy to the output.
Lookups use the actual target array even if the key comes from a
different field. A null offset triggers ordinary evaluation so PHP can
report a deprecation when required.

The [runtime test](../../tests/compiler/operator/boundary-callbacks.phpt)
checks key types, sparse arrays, references, pointer stability, empty
inputs, missing fields, diagnostics and the order of overloaded reads.
The [compiler test](../../phpunit/src/BoundaryCallbackTest.php) checks
forward and reverse iteration, captures and fallback for computed lists.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/boundary-callbacks/workload.php -O2 --job 1 --build-dir build/boundcb-before -o boundcb-before
php bin/tpc.php benchmark/boundary-callbacks/workload.php -O2 --job 1 --build-dir build/boundcb-after -o boundcb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./boundcb-before ./boundcb-after --workload boundary-callbacks --rounds 15 --iterations 15625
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
ldd ./boundcb-before ./boundcb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 37 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.545 for
`mapRecord`. The geometric mean of the time ratios changed from 1.529 to 0.205.

The maximum of the 600 same-round ratios was 0.628. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 36 cases above 1.30, with a maximum of 2.040. The table uses the
15-round comparison against `fad5ae50`. All 71 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapFirst | `array_key_first($r['items'])` | 86.51 | 13.98 | 57.48 | 1.505 | 0.243 |
| mapLast | `array_key_last($r['items'])` | 92.01 | 15.23 | 66.19 | 1.390 | 0.230 |
| mapNested | `array_key_last($r['meta']['items'])` | 106.22 | 19.64 | 76.87 | 1.382 | 0.255 |
| mapDefault | `array_key_first($r['extra'] ?? [])` | 102.85 | 12.70 | 68.08 | 1.511 | 0.187 |
| mapIndex | `array_key_last($r['ids'])` | 94.29 | 13.60 | 61.43 | 1.535 | 0.221 |
| mapStart | `array_key_first($r['ids'])` | 83.81 | 14.14 | 57.23 | 1.464 | 0.247 |
| mapHead | `$r['values'][array_key_first($r['values'])] ?? 0` | 177.06 | 32.50 | 85.18 | 2.079 | 0.382 |
| mapTail | `$r['values'][array_key_last($r['values'])] ?? 0` | 175.65 | 34.63 | 88.38 | 1.987 | 0.392 |
| mapFirstId | `$r['ids'][array_key_first($r['ids'])]` | 113.75 | 22.14 | 70.47 | 1.614 | 0.314 |
| mapLastId | `$r['ids'][array_key_last($r['ids'])]` | 112.22 | 22.70 | 73.40 | 1.529 | 0.309 |
| mapCheck | `array_key_first($r['items']) === 'name'` | 92.41 | 14.45 | 63.58 | 1.453 | 0.227 |
| mapEmpty | `array_key_last($r['items']) === null` | 92.98 | 13.34 | 65.53 | 1.419 | 0.204 |
| mapPair | `[array_key_first($r['items']), array_key_last($r['items'])]` | 195.80 | 54.65 | 121.90 | 1.606 | 0.448 |
| mapRecord | `['id' => $r['id'], 'last' => array_key_last($r['items'])]` | 156.08 | 61.58 | 112.95 | 1.382 | 0.545 |
| mapSpan | `array_key_last($r['ids']) - array_key_first($r['ids'])` | 154.65 | 21.06 | 78.29 | 1.975 | 0.269 |
| mapChoice | `$r['active'] ? array_key_last($r['items']) : array_key_first($r['items'])` | 116.20 | 21.83 | 72.99 | 1.592 | 0.299 |
| filterFirst | `array_key_first($r['items']) === 'name'` | 98.91 | 10.05 | 68.45 | 1.445 | 0.147 |
| filterLast | `array_key_last($r['items']) !== 'id'` | 105.82 | 16.44 | 74.43 | 1.422 | 0.221 |
| filterStart | `array_key_first($r['items']) === 0` | 93.27 | 10.22 | 66.05 | 1.412 | 0.155 |
| filterIndex | `array_key_last($r['ids']) >= 2` | 108.98 | 14.74 | 70.56 | 1.544 | 0.209 |
| filterMissing | `array_key_last($r['items']) === null` | 100.17 | 9.45 | 69.92 | 1.433 | 0.135 |
| filterPresent | `array_key_first($r['extra'] ?? []) !== null` | 114.77 | 11.81 | 76.55 | 1.499 | 0.154 |
| filterNested | `array_key_first($r['meta']['items']) !== '02'` | 120.00 | 21.61 | 82.61 | 1.453 | 0.262 |
| filterCapture | `array_key_last($r['items']) === $target` | 116.17 | 13.82 | 84.21 | 1.380 | 0.164 |
| filterBoth | `array_key_first($r['items']) === 'id' && array_key_last($r['items']) === 'name'` | 103.67 | 9.58 | 70.44 | 1.472 | 0.136 |
| filterActive | `$r['active'] && array_key_last($r['items']) !== null` | 105.41 | 19.62 | 73.68 | 1.431 | 0.266 |
| filterTail | `$r['ids'][array_key_last($r['ids'])] > 31` | 129.50 | 24.90 | 82.61 | 1.568 | 0.301 |
| filterHead | `isset($r['values'][array_key_first($r['values'])])` | 169.70 | 32.96 | 89.48 | 1.897 | 0.368 |
| anyLate | `array_key_first($r['items']) === 'final' && $k > 0` | 96.99 | 6.96 | 72.17 | 1.344 | 0.096 |
| anyMiss | `array_key_last($r['items']) === 'absent' \|\| $k > 64` | 100.41 | 10.38 | 79.92 | 1.256 | 0.130 |
| allLate | `array_key_last($r['items']) !== 'end' && $k < 64` | 102.68 | 10.51 | 81.09 | 1.266 | 0.130 |
| allFull | `array_key_first($r['ids']) === 0 && $k < 64` | 92.93 | 8.31 | 71.25 | 1.304 | 0.117 |
| findLate | `array_key_last($r['items']) === 'end' && $k > 0` | 100.15 | 11.72 | 78.36 | 1.278 | 0.150 |
| keyMiss | `array_key_first($r['extra'] ?? []) === 'absent' \|\| $k > 64` | 110.67 | 6.78 | 82.71 | 1.338 | 0.082 |
| reduceFirst | `$sum + array_key_first($r['ids'])` | 109.02 | 6.64 | 66.11 | 1.649 | 0.100 |
| reduceLast | `$sum + array_key_last($r['ids'])` | 112.66 | 7.12 | 66.14 | 1.703 | 0.108 |
| reduceHead | `$sum + $r['ids'][array_key_first($r['ids'])]` | 133.97 | 16.46 | 79.26 | 1.690 | 0.208 |
| reduceTail | `$sum + $r['ids'][array_key_last($r['ids'])]` | 130.61 | 17.48 | 79.58 | 1.641 | 0.220 |
| reduceDefault | `$sum + ($r['values'][array_key_last($r['values'])] ?? 0)` | 196.15 | 28.01 | 97.05 | 2.021 | 0.289 |
| reduceMatch | `$sum + (array_key_first($r['items']) === 'name' ? $r['id'] : 0)` | 136.38 | 9.96 | 75.33 | 1.810 | 0.132 |
