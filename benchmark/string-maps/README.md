# Writing transformed strings to arrays

Each case warms up for 500 batches, then measures one call that maps
64 records per batch into a new array. The `list` cases append strings.
The `index` and `code` cases write by integer ID and by string key.
The `nested` and `optional` cases append values derived from a nested
field or a nullable field with a literal default. Inputs include mixed
case, spaces and a trailing tab. Timing includes building the source
records, checking the output count each batch and computing the CRC32
of the final array encoded as JSON.

For `ltrim` and `rtrim` with the default character mask the compiler
probes the field, checks for a string and adopts the result of PHP's
trim routine. A constant-bound `substr` on a nested or optional field
uses the same byte range calculation as string comparisons. It acquires
an owned string before the array write, retaining the source if the
range is unchanged. Overloaded reads and non-string inputs fall back
to the original call.

The [runtime fixture](../../tests/compiler/operator/string-maps.phpt)
checks embedded null bytes, empty and unchanged ranges, negative bounds,
custom trim masks, shared input, overloaded offsets and type errors.
The [compiler test](../../phpunit/src/StringMapTest.php) checks the
guards, operand captures and exclusions for dynamic bounds and masks.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/string-maps/workload.php -O2 --job 1 --build-dir build/maps-before -o maps-before
php bin/tpc.php benchmark/string-maps/workload.php -O2 --job 1 --build-dir build/maps-after -o maps-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./maps-before ./maps-after --workload string-maps --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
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
ldd ./maps-before ./maps-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 6 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.041 for
`listTail`. The geometric mean of the time ratios changed from 1.052 to 0.914.

Thirty cases ran faster than Zend. For example, `optionalTail` dropped
from 135.44 ms to 80.23 ms compared with 103.75 ms for Zend. Fourteen
cases ran slower than the earlier TypePHP binary. The largest increases
were 10.2% for `indexTrim` and `indexPrefix`. Both remained below the
1.30 threshold.

The generated C++ matched 29 of the previous 30 workloads. The updated
[string chains](../string-chains/) workload was rebuilt and measured
for nine rounds of 12,500 batches. All 48 checksums matched and the
highest time ratio to Zend was 0.967 (`count`).

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listTrim | `$out[] = trim($row['name'])` | 81.80 | 83.95 | 82.81 | 0.988 | 1.014 |
| listLower | `$out[] = strtolower($row['name'])` | 91.56 | 93.38 | 108.47 | 0.844 | 0.861 |
| listUpper | `$out[] = strtoupper($row['name'])` | 93.32 | 93.89 | 106.48 | 0.876 | 0.882 |
| listNormalize | `$out[] = strtolower(trim($row['name']))` | 131.83 | 129.42 | 136.43 | 0.966 | 0.949 |
| listPrefix | `$out[] = substr($row['name'], 0, 5)` | 94.94 | 96.90 | 100.41 | 0.945 | 0.965 |
| listTail | `$out[] = substr($row['name'], -3)` | 95.27 | 97.48 | 93.61 | 1.018 | 1.041 |
| listLtrim | `$out[] = ltrim($row['name'])` | 108.33 | 67.18 | 78.70 | 1.377 | 0.854 |
| listRight | `$out[] = rtrim($row['name'])` | 118.60 | 79.83 | 90.15 | 1.316 | 0.886 |
| indexTrim | `$out[$row['id']] = trim($row['name'])` | 95.02 | 104.70 | 102.44 | 0.928 | 1.022 |
| indexLower | `$out[$row['id']] = strtolower($row['name'])` | 109.38 | 112.11 | 124.58 | 0.878 | 0.900 |
| indexUpper | `$out[$row['id']] = strtoupper($row['name'])` | 110.58 | 113.53 | 127.79 | 0.865 | 0.888 |
| indexNormalize | `$out[$row['id']] = strtolower(trim($row['name']))` | 152.31 | 148.02 | 156.14 | 0.975 | 0.948 |
| indexPrefix | `$out[$row['id']] = substr($row['name'], 0, 5)` | 101.09 | 111.40 | 118.60 | 0.852 | 0.939 |
| indexTail | `$out[$row['id']] = substr($row['name'], -3)` | 102.43 | 111.22 | 116.11 | 0.882 | 0.958 |
| indexLtrim | `$out[$row['id']] = ltrim($row['name'])` | 113.00 | 83.51 | 96.33 | 1.173 | 0.867 |
| indexRight | `$out[$row['id']] = rtrim($row['name'])` | 123.25 | 93.56 | 108.92 | 1.132 | 0.859 |
| codeTrim | `$out[$row['code']] = trim($row['name'])` | 115.02 | 121.63 | 119.92 | 0.959 | 1.014 |
| codeLower | `$out[$row['code']] = strtolower($row['name'])` | 134.22 | 132.53 | 141.79 | 0.947 | 0.935 |
| codeUpper | `$out[$row['code']] = strtoupper($row['name'])` | 136.78 | 135.69 | 142.86 | 0.957 | 0.950 |
| codeNormalize | `$out[$row['code']] = strtolower(trim($row['name']))` | 172.51 | 175.80 | 174.70 | 0.987 | 1.006 |
| codePrefix | `$out[$row['code']] = substr($row['name'], 0, 5)` | 124.08 | 128.83 | 133.72 | 0.928 | 0.963 |
| codeTail | `$out[$row['code']] = substr($row['name'], -3)` | 122.53 | 131.86 | 129.91 | 0.943 | 1.015 |
| codeLtrim | `$out[$row['code']] = ltrim($row['name'])` | 135.17 | 100.97 | 116.67 | 1.159 | 0.865 |
| codeRight | `$out[$row['code']] = rtrim($row['name'])` | 146.90 | 114.92 | 125.72 | 1.168 | 0.914 |
| nestedTrim | `$out[] = trim($row['meta']['name'])` | 115.76 | 111.52 | 108.22 | 1.070 | 1.031 |
| nestedLower | `$out[] = strtolower($row['meta']['name'])` | 129.03 | 121.79 | 133.07 | 0.970 | 0.915 |
| nestedUpper | `$out[] = strtoupper($row['meta']['name'])` | 129.20 | 124.67 | 128.41 | 1.006 | 0.971 |
| nestedNormalize | `$out[] = strtolower(trim($row['meta']['name']))` | 170.71 | 168.12 | 161.44 | 1.057 | 1.041 |
| nestedPrefix | `$out[] = substr($row['meta']['name'], 0, 5)` | 154.60 | 85.71 | 124.23 | 1.244 | 0.690 |
| nestedTail | `$out[] = substr($row['meta']['name'], -3)` | 147.20 | 86.38 | 116.49 | 1.264 | 0.742 |
| nestedLtrim | `$out[] = ltrim($row['meta']['name'])` | 130.45 | 82.24 | 100.58 | 1.297 | 0.818 |
| nestedRight | `$out[] = rtrim($row['meta']['name'])` | 142.48 | 97.66 | 115.41 | 1.234 | 0.846 |
| optionalTrim | `$out[] = trim($row['alias'] ?? '')` | 99.97 | 96.82 | 93.07 | 1.074 | 1.040 |
| optionalLower | `$out[] = strtolower($row['alias'] ?? '')` | 110.37 | 109.14 | 115.18 | 0.958 | 0.948 |
| optionalUpper | `$out[] = strtoupper($row['alias'] ?? '')` | 113.73 | 106.96 | 118.36 | 0.961 | 0.904 |
| optionalNormalize | `$out[] = strtolower(trim($row['alias'] ?? ''))` | 147.24 | 146.92 | 145.57 | 1.011 | 1.009 |
| optionalPrefix | `$out[] = substr($row['alias'] ?? '', 0, 5)` | 143.75 | 79.55 | 107.67 | 1.335 | 0.739 |
| optionalTail | `$out[] = substr($row['alias'] ?? '', -3)` | 135.44 | 80.23 | 103.75 | 1.305 | 0.773 |
| optionalLtrim | `$out[] = ltrim($row['alias'] ?? '')` | 126.60 | 79.35 | 91.59 | 1.382 | 0.866 |
| optionalRight | `$out[] = rtrim($row['alias'] ?? '')` | 133.82 | 91.51 | 99.96 | 1.339 | 0.915 |
