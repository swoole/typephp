# Removing duplicate values inside row loops

The 40 cases use five input shapes. These include integer lists, tags
mixing strings and integers, nested lists, optional fields and arrays
with string and integer keys. Each batch visits 64 rows after a warm-up
of 128 batches. Projections count the rows and checksum the last serialized
result. Other cases accumulate distinct counts, presence flags, selected
values or lengths.

With the default string comparison, two integers or strings compare equal
after canonical decimal keys are converted to their integer equivalents.
For example, `2` and `"2"` match while `"02"` remains distinct. The
compiler reuses the [value set](../value-sets/README.md) scan. Its 32
slots store the normalized keys, and a collision between unequal keys
sends the operation back to Zend. Other input types and comparison modes
also use Zend's rules.

A full projection of up to 32 entries copies the first occurrence of
each value. It can emit the original key, append the value for
`array_values`, or append the key for `array_keys`. Returning a single
input entry unchanged preserves its next append index after deletions.
Counting and probing literal keys need no intermediate table and can
scan longer lists with few distinct values. A hit still checks later
entries for conversions and exceptions.

The [runtime test](../../tests/compiler/operator/unique-rows.phpt) compares
against dynamic calls and checks sparse inputs, snapshots, references,
long lists, hash collisions, object conversions and ArrayAccess.
The [compiler test](../../phpunit/src/UniqueRowTest.php) checks code
generation and guards for unsupported flags and computed inputs.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/unique-rows/workload.php -O2 --job 1 --build-dir build/uniq-before -o uniq-before
php bin/tpc.php benchmark/unique-rows/workload.php -O2 --job 1 --build-dir build/uniq-after -o uniq-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./uniq-before ./uniq-after --workload unique-rows --rounds 15 --iterations 15625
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
ldd ./uniq-before ./uniq-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 22 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.820 for
`size_labels`. The geometric mean of the time ratios changed from 1.324 to 0.474.

Of the 600 same-round comparisons, 598 were within 1.30. In round 13,
`copy_nested` and `copy_values_nested` reached 3.886 and 1.825 times Zend.
A separate nine-round repeat with the same binaries and inputs had a
maximum median ratio of 0.779. Of its 360 paired comparisons, 17 exceeded
1.30 and the peak was 3.243 for `copy_values_ids`. Fifteen exceedances
were in rounds three and four. No samples were removed. The 1.30 limit
here applies to medians. Individual timings can vary substantially.

A five-round screen with 1,536 batches using the compiler immediately
before this change found 24 cases above 1.30, with a maximum of 1.717.
The table uses the 15-round comparison against `fad5ae50`. All 82
previous benchmark main C++ files were unchanged in the initial check.

An additional local test measured `count(array_unique($qty))` with
`$qty[$i] = $i % 7` for eight or 64 entries. It ran 500 warm-up
iterations and alternated TypePHP and Zend over nine rounds. Median
times were 11.14 and 118.80 ms for 500,000 iterations at eight entries,
and 22.84 and 123.24 ms for 125,000 iterations at 64 entries.
The supplementary results are separate from the table.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copy_ids | `array_unique($r['ids'])` | 152.72 | 84.90 | 130.09 | 1.174 | 0.653 |
| copy_values_ids | `array_values(array_unique($r['ids']))` | 168.91 | 87.39 | 142.34 | 1.187 | 0.614 |
| copy_keys_ids | `array_keys(array_unique($r['ids']))` | 202.48 | 89.17 | 170.33 | 1.189 | 0.524 |
| count_ids | `count(array_unique($r['ids']))` | 136.91 | 46.87 | 116.52 | 1.175 | 0.402 |
| has_ids | `isset(array_unique($r['ids'])[1])` | 149.26 | 48.39 | 129.60 | 1.152 | 0.373 |
| has_values_ids | `isset(array_values(array_unique($r['ids']))[2])` | 172.13 | 51.95 | 150.58 | 1.143 | 0.345 |
| read_ids | `array_unique($r['ids'])[1] ?? -1` | 181.33 | 68.96 | 124.49 | 1.457 | 0.554 |
| read_values_ids | `array_values(array_unique($r['ids']))[1] ?? -1` | 217.01 | 70.00 | 140.49 | 1.545 | 0.498 |
| copy_tags | `array_unique($r['tags'])` | 143.32 | 63.23 | 102.82 | 1.394 | 0.615 |
| copy_values_tags | `array_values(array_unique($r['tags']))` | 165.90 | 64.18 | 124.17 | 1.336 | 0.517 |
| copy_keys_tags | `array_keys(array_unique($r['tags']))` | 193.77 | 62.10 | 142.53 | 1.360 | 0.436 |
| count_tags | `count(array_unique($r['tags']))` | 128.91 | 26.73 | 94.10 | 1.370 | 0.284 |
| has_tags | `isset(array_unique($r['tags'])[2])` | 146.51 | 28.58 | 107.22 | 1.366 | 0.267 |
| has_values_tags | `isset(array_values(array_unique($r['tags']))[2])` | 171.69 | 28.23 | 125.11 | 1.372 | 0.226 |
| size_tags | `strlen(array_unique($r['tags'])[0] ?? '')` | 184.90 | 71.91 | 108.09 | 1.711 | 0.665 |
| size_values_tags | `count(array_values(array_unique($r['tags'])))` | 156.53 | 28.81 | 113.94 | 1.374 | 0.253 |
| copy_nested | `array_unique($r['meta']['ids'])` | 180.87 | 96.89 | 142.43 | 1.270 | 0.680 |
| copy_values_nested | `array_values(array_unique($r['meta']['ids']))` | 203.13 | 100.56 | 157.20 | 1.292 | 0.640 |
| copy_keys_nested | `array_keys(array_unique($r['meta']['ids']))` | 231.28 | 107.19 | 180.73 | 1.280 | 0.593 |
| count_nested | `count(array_unique($r['meta']['ids']))` | 169.33 | 58.30 | 137.70 | 1.230 | 0.423 |
| has_nested | `isset(array_unique($r['meta']['ids'])[3])` | 189.31 | 62.32 | 150.71 | 1.256 | 0.414 |
| has_values_nested | `isset(array_values(array_unique($r['meta']['ids']))[2])` | 211.17 | 61.66 | 162.36 | 1.301 | 0.380 |
| read_nested | `array_unique($r['meta']['ids'])[3] ?? -1` | 201.52 | 77.71 | 144.12 | 1.398 | 0.539 |
| read_values_nested | `array_values(array_unique($r['meta']['ids']))[1] ?? -1` | 231.24 | 83.09 | 161.64 | 1.431 | 0.514 |
| copy_extra | `array_unique($r['extra'] ?? [])` | 130.66 | 61.86 | 99.11 | 1.318 | 0.624 |
| copy_values_extra | `array_values(array_unique($r['extra'] ?? []))` | 148.22 | 61.48 | 112.43 | 1.318 | 0.547 |
| copy_keys_extra | `array_keys(array_unique($r['extra'] ?? []))` | 177.66 | 63.66 | 123.89 | 1.434 | 0.514 |
| count_extra | `count(array_unique($r['extra'] ?? []))` | 128.44 | 33.15 | 88.63 | 1.449 | 0.374 |
| has_extra | `isset(array_unique($r['extra'] ?? [])[2])` | 139.64 | 34.73 | 106.46 | 1.312 | 0.326 |
| has_values_extra | `isset(array_values(array_unique($r['extra'] ?? []))[2])` | 164.70 | 34.55 | 117.77 | 1.399 | 0.293 |
| read_extra | `array_unique($r['extra'] ?? [])[2] ?? -1` | 166.51 | 54.01 | 102.14 | 1.630 | 0.529 |
| read_values_extra | `array_values(array_unique($r['extra'] ?? []))[1] ?? -1` | 184.95 | 56.34 | 115.32 | 1.604 | 0.489 |
| copy_labels | `array_unique($r['labels'])` | 177.29 | 110.77 | 144.78 | 1.225 | 0.765 |
| copy_values_labels | `array_values(array_unique($r['labels']))` | 223.15 | 117.04 | 188.34 | 1.185 | 0.621 |
| copy_keys_labels | `array_keys(array_unique($r['labels']))` | 217.82 | 112.22 | 184.88 | 1.178 | 0.607 |
| count_labels | `count(array_unique($r['labels']))` | 154.15 | 64.78 | 123.13 | 1.252 | 0.526 |
| has_labels | `isset(array_unique($r['labels'])['end'])` | 176.06 | 72.07 | 138.95 | 1.267 | 0.519 |
| has_values_labels | `isset(array_values(array_unique($r['labels']))[2])` | 218.85 | 78.49 | 191.26 | 1.144 | 0.410 |
| size_labels | `strlen(array_unique($r['labels'])['end'] ?? '')` | 216.12 | 116.04 | 141.58 | 1.526 | 0.820 |
| size_values_labels | `count(array_values(array_unique($r['labels'])))` | 206.08 | 74.41 | 168.88 | 1.220 | 0.441 |
