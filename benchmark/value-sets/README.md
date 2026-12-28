# Building and querying value sets

These loops call `array_flip`, `array_count_values` and `array_fill_keys`
on short arrays within each row. Each of the four operations (building
a table, counting distinct keys, testing membership and fetching a value
with a default) has ten cases. Batches contain 64 rows. Inputs include
duplicate integers and strings, numeric strings, mixed source keys,
nested lists and missing or null optional fields. Each case warms up for
128 batches. Table projections include the count for each batch and a CRC32
of the last serialized output. Other cases accumulate values or flags.

For a stable source and a literal fill value, the compiler can reuse the
PHPX writable dimension lookup to preserve PHP key normalization and
insertion order. The full flip path uses PHPX's existing flip helper.
A single literal lookup only needs the last matching source key, the
number of matches or the fill value. It scans the remaining elements
after a hit because they can trigger a warning or an object conversion.
An unsupported element sends the entire call through Zend before any
user code has run.

Counting any of the three results gives the number of distinct keys.
For up to 32 entries, a stack table tracks occupied positions with a bit
mask. Equal hashes still require equal keys. Distinct keys at the same
position, larger inputs and unexpected element types use the complete
table operation. Integer 2 and string `"2"` share a key while `"02"`
retains its own entry.

The [runtime test](../../tests/compiler/operator/value-sets.phpt) compares
tables with dynamic calls and covers references, sparse arrays, collisions,
warnings, conversions and ArrayAccess. The [compiler test](../../phpunit/src/ValueSetTest.php)
checks the generated loops and exclusions for computed inputs, dynamic
fill values and variable lookups.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/value-sets/workload.php -O2 --job 1 --build-dir build/valset-before -o valset-before
php bin/tpc.php benchmark/value-sets/workload.php -O2 --job 1 --build-dir build/valset-after -o valset-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./valset-before ./valset-after --workload value-sets --rounds 15 --iterations 15625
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
ldd ./valset-before ./valset-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 32 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.907 for
`copy_flip_tags`. The geometric mean of the time ratios changed from 1.399 to 0.410.

The maximum of the 600 same-round ratios was 1.087. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 30 cases above 1.30, with a maximum of 1.882. The table uses the
15-round comparison against `fad5ae50`. All 81 earlier workloads produced
byte-identical main C++ files before and after this change.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copy_flip_ids | `array_flip($r['ids'])` | 69.81 | 66.67 | 77.79 | 0.897 | 0.857 |
| count_flip_ids | `count(array_flip($r['ids']))` | 76.61 | 20.75 | 69.39 | 1.104 | 0.299 |
| has_flip_ids | `isset(array_flip($r['ids'])[2])` | 87.22 | 18.89 | 83.60 | 1.043 | 0.226 |
| copy_freq_ids | `array_count_values($r['ids'])` | 99.50 | 60.25 | 76.44 | 1.302 | 0.788 |
| count_freq_ids | `count(array_count_values($r['ids']))` | 88.99 | 21.96 | 68.31 | 1.303 | 0.321 |
| has_freq_ids | `isset(array_count_values($r['ids'])[2])` | 107.44 | 16.44 | 82.26 | 1.306 | 0.200 |
| read_freq_ids | `array_count_values($r['ids'])[2] ?? -1` | 130.20 | 30.84 | 76.53 | 1.701 | 0.403 |
| copy_fill_ids | `array_fill_keys($r['ids'], 1)` | 101.52 | 61.80 | 76.33 | 1.330 | 0.810 |
| count_fill_ids | `count(array_fill_keys($r['ids'], 1))` | 93.54 | 21.69 | 68.15 | 1.373 | 0.318 |
| has_fill_ids | `isset(array_fill_keys($r['ids'], 1)[2])` | 104.26 | 18.16 | 81.58 | 1.278 | 0.223 |
| copy_flip_tags | `array_flip($r['labels'])` | 78.21 | 77.62 | 85.58 | 0.914 | 0.907 |
| has_flip_tags | `isset(array_flip($r['tags'])['red'])` | 94.32 | 24.42 | 84.93 | 1.111 | 0.288 |
| read_flip_tags | `array_flip($r['tags'])['red'] ?? -1` | 124.55 | 39.76 | 81.07 | 1.536 | 0.490 |
| copy_freq_tags | `array_count_values($r['labels'])` | 121.25 | 66.50 | 86.45 | 1.402 | 0.769 |
| has_freq_tags | `isset(array_count_values($r['tags'])['red'])` | 113.80 | 23.12 | 91.49 | 1.244 | 0.253 |
| read_freq_tags | `array_count_values($r['tags'])['red'] ?? -1` | 146.79 | 36.59 | 85.79 | 1.711 | 0.427 |
| copy_fill_tags | `array_fill_keys($r['tags'], true)` | 101.95 | 64.52 | 79.74 | 1.279 | 0.809 |
| count_fill_tags | `count(array_fill_keys($r['tags'], true))` | 94.92 | 25.83 | 67.61 | 1.404 | 0.382 |
| has_fill_tags | `isset(array_fill_keys($r['tags'], true)['red'])` | 113.10 | 23.25 | 83.50 | 1.355 | 0.278 |
| read_fill_tags | `array_fill_keys($r['tags'], true)['red'] ?? -1` | 157.47 | 50.24 | 94.14 | 1.673 | 0.534 |
| count_flip_nested | `count(array_flip($r['meta']['tags']))` | 118.63 | 32.83 | 82.05 | 1.446 | 0.400 |
| has_flip_nested | `isset(array_flip($r['meta']['tags'])['blue'])` | 138.99 | 27.72 | 96.77 | 1.436 | 0.287 |
| read_flip_nested | `array_flip($r['meta']['tags'])['blue'] ?? -1` | 161.44 | 43.33 | 93.67 | 1.723 | 0.463 |
| copy_freq_nested | `array_count_values($r['meta']['tags'])` | 139.80 | 67.16 | 100.07 | 1.397 | 0.671 |
| count_freq_nested | `count(array_count_values($r['meta']['tags']))` | 122.80 | 31.64 | 87.35 | 1.406 | 0.362 |
| read_freq_nested | `array_count_values($r['meta']['tags'])['blue'] ?? -1` | 166.16 | 41.67 | 100.12 | 1.660 | 0.416 |
| count_fill_nested | `count(array_fill_keys($r['meta']['tags'], 1))` | 115.29 | 33.27 | 82.92 | 1.390 | 0.401 |
| read_fill_nested | `array_fill_keys($r['meta']['tags'], 1)['blue'] ?? -1` | 154.98 | 46.02 | 100.54 | 1.541 | 0.458 |
| copy_flip_extra | `array_flip($r['extra'] ?? [])` | 105.41 | 51.58 | 73.05 | 1.443 | 0.706 |
| count_flip_extra | `count(array_flip($r['extra'] ?? []))` | 96.95 | 19.74 | 66.37 | 1.461 | 0.297 |
| has_flip_extra | `isset(array_flip($r['extra'] ?? [])[1])` | 106.67 | 16.95 | 81.58 | 1.308 | 0.208 |
| read_flip_extra | `array_flip($r['extra'] ?? [])[1] ?? -1` | 129.96 | 36.94 | 76.26 | 1.704 | 0.484 |
| copy_freq_extra | `array_count_values($r['extra'] ?? [])` | 108.21 | 45.86 | 68.27 | 1.585 | 0.672 |
| count_freq_extra | `count(array_count_values($r['extra'] ?? []))` | 97.63 | 20.07 | 61.86 | 1.578 | 0.324 |
| has_freq_extra | `isset(array_count_values($r['extra'] ?? [])[1])` | 110.07 | 15.66 | 78.81 | 1.397 | 0.199 |
| read_freq_extra | `array_count_values($r['extra'] ?? [])[1] ?? -1` | 130.27 | 36.92 | 71.69 | 1.817 | 0.515 |
| copy_fill_extra | `array_fill_keys($r['extra'] ?? [], 0)` | 104.11 | 45.71 | 69.45 | 1.499 | 0.658 |
| count_fill_extra | `count(array_fill_keys($r['extra'] ?? [], 0))` | 94.68 | 19.58 | 61.71 | 1.534 | 0.317 |
| has_fill_extra | `isset(array_fill_keys($r['extra'] ?? [], 0)[1])` | 107.67 | 16.84 | 80.02 | 1.345 | 0.210 |
| read_fill_extra | `array_fill_keys($r['extra'] ?? [], 0)[1] ?? -1` | 129.73 | 35.94 | 75.80 | 1.711 | 0.474 |
