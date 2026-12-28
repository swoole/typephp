# Array key intersections and differences in callbacks

This PHP 8.4+ workload measures 16 maps, 12 filters, six queries and six
reductions over batches of 64 rows. The inputs include dense and sparse
integer keys, strings, nested fields, optional arrays and null mask values.
Queries reach the last row or scan the entire batch. Maps and filters
accumulate counts and checksum the final serialized result. Queries
accumulate IDs, keys or booleans. Reductions sum counts, selected values
or matching IDs.

The compiler checks two input arrays in source order. Either may be a
local array captured by value. A full projection walks the first input,
tests key membership in the second and copies selected entries in order.
Both operations retain integer keys and shared references. A null mask
value still counts as a present key.

When only the size is needed, the loop scans the table with fewer used
slots. Each common key increments the intersection count or decrements
the difference count from the size of the first table. Reading one literal
key probes the mask and, if selected, reads only that entry from the first
array. Neither operation creates the intermediate result array.

The [runtime test](../../tests/compiler/operator/key-set-callbacks.phpt)
compares results against dynamic calls over 64 input pairs and a keyed row.
It checks holes, negative and binary keys, null values, captured arrays,
shared references, overloaded offsets, warnings and short circuits.
The [compiler test](../../phpunit/src/KeySetCallbackTest.php) checks the
generated loops and fallback for dynamic keys, extra arguments, nonempty
defaults and by-reference captures.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/key-set-callbacks/workload.php -O2 --job 1 --build-dir build/keysetcb-before -o keysetcb-before
php bin/tpc.php benchmark/key-set-callbacks/workload.php -O2 --job 1 --build-dir build/keysetcb-after -o keysetcb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./keysetcb-before ./keysetcb-after --workload key-set-callbacks --rounds 15 --iterations 15625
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
ldd ./keysetcb-before ./keysetcb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

At baseline `fad5ae50`, 37 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.641 for
`mapHidden`. The geometric mean of the time ratios changed from 1.435 to 0.233.

The maximum of the 600 same-round ratios was 0.767. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 22 cases above 1.30, with a maximum of 1.798. The table uses the
15-round comparison against `fad5ae50`. All 75 earlier workloads produced
byte-identical main C++ files before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapSelect | `array_intersect_key($r['fields'], $r['patch'])` | 203.90 | 58.72 | 123.30 | 1.654 | 0.476 |
| mapExclude | `array_diff_key($r['fields'], $r['patch'])` | 197.77 | 68.48 | 125.01 | 1.582 | 0.548 |
| mapList | `array_intersect_key($r['items'], $r['more'])` | 195.36 | 55.94 | 125.83 | 1.553 | 0.445 |
| mapRemainder | `array_diff_key($r['items'], $r['more'])` | 186.71 | 53.76 | 109.18 | 1.710 | 0.492 |
| mapAllowed | `array_intersect_key($r['fields'], $allow)` | 189.50 | 48.02 | 122.10 | 1.552 | 0.393 |
| mapHidden | `array_diff_key($r, $hidden)` | 191.01 | 98.26 | 153.29 | 1.246 | 0.641 |
| mapRow | `array_intersect_key($r, $allow)` | 127.98 | 75.70 | 143.52 | 0.892 | 0.527 |
| mapMissing | `array_diff_key($r['patch'], $r['fields'])` | 220.21 | 86.74 | 147.63 | 1.492 | 0.588 |
| mapNested | `array_intersect_key($r['meta']['fields'], $r['patch'])` | 217.34 | 58.99 | 145.88 | 1.490 | 0.404 |
| mapDefault | `array_intersect_key(($r['extra'] ?? []), $r['patch'])` | 181.21 | 43.39 | 122.84 | 1.475 | 0.353 |
| mapExtra | `array_diff_key(($r['extra'] ?? []), $allow)` | 189.34 | 46.22 | 126.08 | 1.502 | 0.367 |
| mapPair | `[array_intersect_key($r['fields'], $r['patch']), array_diff_key($r['fields'], $r['patch'])]` | 410.23 | 145.99 | 258.51 | 1.587 | 0.565 |
| mapId | `array_intersect_key($r['fields'], $r['patch'])['id'] ?? 0` | 232.36 | 33.19 | 144.81 | 1.605 | 0.229 |
| mapFirst | `array_diff_key($r['items'], $r['more'])[0] ?? 0` | 202.45 | 22.56 | 127.73 | 1.585 | 0.177 |
| mapSize | `count(array_intersect_key($r['fields'], $allow))` | 177.52 | 29.29 | 124.76 | 1.423 | 0.235 |
| mapCount | `count(array_diff_key($r['patch'], $r['fields']))` | 210.08 | 33.63 | 149.89 | 1.402 | 0.224 |
| filterCommon | `count(array_intersect_key($r['fields'], $r['patch'])) > 0` | 207.48 | 35.44 | 143.56 | 1.445 | 0.247 |
| filterOther | `count(array_diff_key($r['fields'], $r['patch'])) === 1` | 214.03 | 34.92 | 143.50 | 1.492 | 0.243 |
| filterList | `count(array_intersect_key($r['items'], $r['more'])) >= 2` | 198.56 | 28.49 | 143.42 | 1.384 | 0.199 |
| filterLeft | `count(array_diff_key($r['items'], $r['more'])) !== 0` | 186.15 | 25.83 | 130.49 | 1.426 | 0.198 |
| filterAllowed | `count(array_intersect_key($r['fields'], $allow)) > 1` | 182.81 | 27.19 | 135.35 | 1.351 | 0.201 |
| filterDefault | `count(array_intersect_key(($r['extra'] ?? []), $r['patch'])) === 0` | 195.98 | 27.35 | 135.26 | 1.449 | 0.202 |
| filterId | `isset(array_intersect_key($r['fields'], $r['patch'])['id'])` | 214.96 | 29.51 | 147.78 | 1.455 | 0.200 |
| filterName | `isset(array_diff_key($r['fields'], $r['patch'])['name'])` | 219.17 | 29.28 | 145.16 | 1.510 | 0.202 |
| filterIndex | `isset(array_intersect_key($r['items'], $r['more'])[1])` | 216.29 | 24.21 | 146.24 | 1.479 | 0.166 |
| filterSparse | `isset(array_diff_key($r['items'], $r['more'])[3])` | 194.37 | 17.75 | 131.92 | 1.473 | 0.135 |
| filterBoth | `$r['active'] && count(array_diff_key(($r['extra'] ?? []), $allow)) > 0` | 173.10 | 25.37 | 130.58 | 1.326 | 0.194 |
| filterCompare | `count(array_intersect_key($r['fields'], $r['patch'])) === count(array_diff_key($r['fields'], $r['patch']))` | 355.13 | 54.18 | 226.10 | 1.571 | 0.240 |
| anyLate | `isset(array_intersect_key($r['fields'], $allow)['final']) && $k > 0` | 201.14 | 23.92 | 146.04 | 1.377 | 0.164 |
| anyMiss | `count(array_diff_key($r['fields'], $r['patch'])) > 8 \|\| $k > 64` | 209.04 | 29.99 | 152.30 | 1.373 | 0.197 |
| allLate | `count(array_intersect_key($r['items'], $r['more'])) < 5 && $k < 64` | 196.40 | 20.79 | 142.53 | 1.378 | 0.146 |
| allFull | `isset(array_intersect_key($r, $allow)['id']) && $k < 64` | 150.87 | 13.36 | 159.01 | 0.949 | 0.084 |
| findLate | `isset(array_diff_key($r['fields'], $r['patch'])['final']) && $k > 0` | 226.43 | 29.03 | 161.68 | 1.401 | 0.180 |
| keyMiss | `isset(array_diff_key($r['items'], $r['more'])[10]) \|\| $k > 64` | 194.18 | 15.41 | 135.84 | 1.430 | 0.113 |
| reduceCount | `$sum + count(array_intersect_key($r['fields'], $r['patch']))` | 202.69 | 27.38 | 146.70 | 1.382 | 0.187 |
| reduceMissing | `$sum + count(array_diff_key($r['patch'], $r['fields']))` | 218.26 | 26.66 | 164.40 | 1.328 | 0.162 |
| reduceDefault | `$sum + count(array_diff_key(($r['extra'] ?? []), $allow))` | 185.45 | 14.25 | 138.49 | 1.339 | 0.103 |
| reduceFirst | `$sum + (array_intersect_key($r['items'], $r['more'])[0] ?? 0)` | 240.43 | 12.94 | 147.24 | 1.633 | 0.088 |
| reduceId | `$sum + (array_intersect_key($r['fields'], $allow)['id'] ?? 0)` | 230.73 | 19.58 | 152.51 | 1.513 | 0.128 |
| reduceSelected | `$sum + (isset(array_diff_key($r['fields'], $r['patch'])['name']) ? $r['id'] : 0)` | 253.46 | 25.63 | 158.25 | 1.602 | 0.162 |
