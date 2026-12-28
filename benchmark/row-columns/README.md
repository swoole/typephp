# Extracting columns from short lists of records

The 40 loops use `array_column` in 10 projections, eight counts, six sums,
eight reads with defaults and eight presence checks. Each batch contains
64 rows with two to six records per list. Records include numeric offsets,
missing fields, explicit nulls, duplicate indices and strings like `2`
and `02`. Optional sources can be absent, null or empty. Each case warms
up for 128 batches. Projections count the rows and checksum the final
serialized output. The other cases accumulate values or flags.

The compiler borrows a list from a stable local or literal field path.
For plain array records it copies each selected value, skipping missing
fields and keeping explicit nulls. A null column selects the whole record.
Missing indices append. Zend's hash table operations normalize integer
string keys and keep the original position of a duplicate index.
Before falling back to PHP for objects, unsupported indices or errors,
the generated code releases partial results.

Without an index, counting a column or summing integer fields can use
one scan without allocating a result array. A sum encountering a different
type or integer overflow replays the builtins. Indexed reductions use
the projected table so they see the final value for each key.

The [runtime test](../../tests/compiler/operator/row-columns.phpt)
covers reference snapshots, missing fields, repeated indices, magic
getters, ArrayAccess, errors and overflow. The
[compiler test](../../phpunit/src/RowColumnTest.php) also checks that
dynamic keys and computed sources keep the ordinary call.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-columns/workload.php -O2 --job 1 --build-dir build/rowcol-before -o rowcol-before
php bin/tpc.php benchmark/row-columns/workload.php -O2 --job 1 --build-dir build/rowcol-after -o rowcol-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./rowcol-before ./rowcol-after --workload row-columns --rounds 15 --iterations 15625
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
ldd ./rowcol-before ./rowcol-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 16 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.054 for
`read_qty`. The geometric mean of the time ratios changed from 1.271 to 0.724.

All 600 same-round ratios were within 1.30, with a maximum of 1.140.
A separate five-round screen with 1,536 batches and the compiler just
before this change found 20 cases above 1.30, with a maximum of 1.601.
The table uses the 15-round comparison against `fad5ae50`. All 80 earlier
workloads produced byte-identical main C++ files before and after the change.

An intermediate build still used a generic lookup for nested reads.
In its separate 15-round run, `read_records` and `has_records` reached
1.144 and 1.086 times Zend's median. Eleven of 600 individual ratios
exceeded 1.30, peaking at 2.144 for `count_byid`. The final build uses
the existing dimension probes for literal paths, bringing the two
nested reads to 0.770 and 0.700. The runs include all samples. Variation
in other cases cannot be attributed to this lookup change.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copy_qty | `array_column($r['items'], 'qty')` | 124.21 | 98.59 | 108.74 | 1.142 | 0.907 |
| count_qty | `count(array_column($r['items'], 'qty'))` | 112.55 | 50.78 | 96.14 | 1.171 | 0.528 |
| read_qty | `array_column($r['items'], 'qty')[0] ?? 0` | 140.32 | 114.76 | 108.93 | 1.288 | 1.054 |
| has_qty | `isset(array_column($r['items'], 'qty')[0])` | 125.26 | 93.78 | 108.93 | 1.150 | 0.861 |
| copy_id | `array_column($r['items'], 'id')` | 125.06 | 102.00 | 111.05 | 1.126 | 0.918 |
| copy_byid | `array_column($r['items'], 'qty', 'id')` | 208.25 | 136.14 | 180.69 | 1.153 | 0.753 |
| count_byid | `count(array_column($r['items'], 'qty', 'id'))` | 193.65 | 145.96 | 172.75 | 1.121 | 0.845 |
| read_byid | `array_column($r['items'], 'qty', 'id')[3] ?? 0` | 220.29 | 158.39 | 184.39 | 1.195 | 0.859 |
| has_byid | `isset(array_column($r['items'], 'qty', 'id')[3])` | 212.87 | 139.04 | 190.30 | 1.119 | 0.731 |
| copy_code | `array_column($r['items'], 'qty', 'code')` | 218.27 | 146.33 | 189.08 | 1.154 | 0.774 |
| count_code | `count(array_column($r['items'], 'qty', 'code'))` | 213.20 | 146.48 | 169.81 | 1.256 | 0.863 |
| read_code | `array_column($r['items'], 'qty', 'code')['a'] ?? 0` | 249.02 | 164.86 | 187.91 | 1.325 | 0.877 |
| has_code | `isset(array_column($r['items'], 'qty', 'code')['a'])` | 232.93 | 147.74 | 189.33 | 1.230 | 0.780 |
| copy_records | `array_column($r['items'], null, 'id')` | 221.89 | 135.28 | 191.60 | 1.158 | 0.706 |
| count_records | `count(array_column($r['items'], null, 'id'))` | 196.57 | 135.98 | 172.49 | 1.140 | 0.788 |
| read_records | `array_column($r['items'], null, 'id')[2]['amount'] ?? 0` | 288.52 | 153.91 | 199.96 | 1.443 | 0.770 |
| has_records | `isset(array_column($r['items'], null, 'id')[2]['amount'])` | 276.65 | 138.60 | 198.01 | 1.397 | 0.700 |
| copy_names | `array_column($r['items'], null, 'code')` | 210.93 | 127.75 | 188.09 | 1.121 | 0.679 |
| copy_cell | `array_column($r['cells'], 1)` | 122.81 | 79.58 | 96.24 | 1.276 | 0.827 |
| count_cell | `count(array_column($r['cells'], 1))` | 102.77 | 35.66 | 81.31 | 1.264 | 0.439 |
| sum_cell | `array_sum(array_column($r['cells'], 1))` | 142.46 | 43.51 | 101.73 | 1.400 | 0.428 |
| read_cell | `array_column($r['cells'], 1)[0] ?? 0` | 139.77 | 90.96 | 90.93 | 1.537 | 1.000 |
| has_cell | `isset(array_column($r['cells'], 1)[0])` | 116.16 | 78.38 | 92.03 | 1.262 | 0.852 |
| copy_keyed | `array_column($r['cells'], 1, 0)` | 209.86 | 109.23 | 170.78 | 1.229 | 0.640 |
| count_keyed | `count(array_column($r['cells'], 1, 0))` | 193.66 | 118.46 | 159.22 | 1.216 | 0.744 |
| sum_keyed | `array_sum(array_column($r['cells'], 1, 0))` | 233.76 | 157.50 | 174.85 | 1.337 | 0.901 |
| read_keyed | `array_column($r['cells'], 1, 0)[2] ?? 0` | 228.15 | 135.19 | 174.50 | 1.307 | 0.775 |
| has_keyed | `isset(array_column($r['cells'], 1, 0)[2])` | 198.35 | 114.02 | 175.94 | 1.127 | 0.648 |
| copy_nested | `array_column($r['meta']['items'], 'amount')` | 167.26 | 117.24 | 133.11 | 1.257 | 0.881 |
| count_nested | `count(array_column($r['meta']['items'], 'amount'))` | 152.46 | 63.92 | 115.87 | 1.316 | 0.552 |
| sum_nested | `array_sum(array_column($r['meta']['items'], 'amount'))` | 190.11 | 71.47 | 136.36 | 1.394 | 0.524 |
| read_nested | `array_column($r['meta']['items'], 'amount')[1] ?? 0` | 182.56 | 124.58 | 126.77 | 1.440 | 0.983 |
| has_nested | `isset(array_column($r['meta']['items'], 'amount')[1])` | 164.01 | 110.04 | 132.28 | 1.240 | 0.832 |
| copy_extra | `array_column($r['extra'] ?? [], 'amount')` | 123.97 | 64.32 | 90.97 | 1.363 | 0.707 |
| count_extra | `count(array_column($r['extra'] ?? [], 'amount'))` | 112.83 | 32.15 | 80.21 | 1.407 | 0.401 |
| sum_extra | `array_sum(array_column($r['extra'] ?? [], 'amount'))` | 142.03 | 35.44 | 93.99 | 1.511 | 0.377 |
| read_extra | `array_column($r['extra'] ?? [], 'amount')[0] ?? 0` | 140.49 | 82.40 | 90.67 | 1.550 | 0.909 |
| has_extra | `isset(array_column($r['extra'] ?? [], 'amount')[0])` | 123.06 | 61.94 | 93.07 | 1.322 | 0.666 |
| sum_amount | `array_sum(array_column($r['items'], 'amount'))` | 160.42 | 55.77 | 117.30 | 1.368 | 0.475 |
| sum_prices | `array_sum(array_column($r['items'], 'amount', 'code'))` | 247.17 | 179.56 | 195.04 | 1.267 | 0.921 |
