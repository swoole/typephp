# Comparisons and membership tests on optional fields

Each case counts matches over 64 rows with HTTP status codes, role names,
numeric strings, nulls and booleans. Some nested keys are missing. The last
five cases read single values from a column. Every case warms up for 500
batches before timing.

When the operands are stable, the compiler can compare scalar fields or a
mixed local selected by `??` without first copying them into temporary PHP
values. A missing or null field selects the default. Zero, false and the
empty string keep their original types. Loose comparisons against decimal
integer constants can parse the other string once. Non-integral numbers,
exponents and overflows keep Zend's comparison rules.

A strict `in_array` test on a coalesced value can reuse the scalar tests
used for `match` when the list has up to eight literal entries. Computed
keys, unpacking, references and dynamic entries retain ordinary evaluation.
If a read requires PHP code, the probe stops before any callback runs and
the original condition executes in order.

The [runtime test](../../tests/compiler/operator/row-filters.phpt) checks
numeric strings, embedded NUL bytes, references, overloaded offsets and
exceptions. The [code generation test](../../phpunit/src/RowFilterTest.php)
checks both eligible and excluded expressions.

## Reproduce

Set `BASELINE` to a checkout of `686b740a`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-filters/workload.php -O2 --job 1 --build-dir build/filters-before -o filters-before
php bin/tpc.php benchmark/row-filters/workload.php -O2 --job 1 --build-dir build/filters-after -o filters-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./filters-before ./filters-after --workload row-filters --rounds 15 --iterations 31250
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
ldd ./filters-before ./filters-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 15 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.091 for
`range`. The geometric mean of the time ratios changed from 1.150 to 0.677.

Of the 40 cases, 38 ran faster than Zend and 36 ran faster than the previous
TypePHP build. Four medians increased relative to the previous build.
The increases were 7.9% for `truth`, 4.7% for `limit`, 0.5% for `compare`
and 0.1% for `flag`. All four still took less time than Zend. The table
reports every case, including these increases.

The generated workload C++ matched the saved output for all 20 earlier
suites byte for byte. The container changes in `47931ab4` also left the
generated code for this suite unchanged. The runtime fixture compiled
with `-O2` produced the same output as PHP 8.5.13.

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| role | `($row['role'] ?? '') === 'admin'` | 42.61 | 42.10 | 55.77 | 0.764 | 0.755 |
| other | `($row['role'] ?? 'guest') !== 'guest'` | 46.89 | 40.34 | 54.54 | 0.860 | 0.740 |
| loose | `($row['role'] ?? '') == 'editor'` | 110.61 | 45.15 | 49.37 | 2.240 | 0.915 |
| reverse | `'admin' === ($row['role'] ?? '')` | 55.91 | 37.92 | 57.87 | 0.966 | 0.655 |
| local | `($row['role'] ?? '') === $wanted` | 65.42 | 33.71 | 59.36 | 1.102 | 0.568 |
| blank | `($row['role'] ?? '') === ''` | 54.06 | 34.21 | 53.25 | 1.015 | 0.642 |
| missing | `($row['note'] ?? '') !== ''` | 54.32 | 32.67 | 48.92 | 1.110 | 0.668 |
| nested | `($row['meta']['role'] ?? '') === 'admin'` | 90.63 | 51.56 | 84.30 | 1.075 | 0.612 |
| deep | `($row['meta']['role'] ?? 'guest') !== 'guest'` | 89.86 | 57.76 | 81.06 | 1.109 | 0.713 |
| numStr | `($row['num'] ?? '') === '1'` | 62.56 | 46.97 | 62.71 | 0.998 | 0.749 |
| numeric | `($row['num'] ?? '') == '1'` | 132.59 | 62.73 | 87.86 | 1.509 | 0.714 |
| number | `($row['num'] ?? 0) == 1` | 104.26 | 60.63 | 88.33 | 1.180 | 0.686 |
| bool | `($row['active'] ?? false) === true` | 51.15 | 29.01 | 39.59 | 1.292 | 0.733 |
| disabled | `($row['active'] ?? true) !== true` | 53.02 | 29.18 | 41.69 | 1.272 | 0.700 |
| truth | `$row['active'] ?? false` | 28.57 | 30.82 | 41.19 | 0.694 | 0.748 |
| flag | `($row['active'] ?? false) && ($row['role'] ?? '') !== ''` | 53.92 | 53.95 | 64.35 | 0.838 | 0.838 |
| code | `($row['code'] ?? 0) === 200` | 31.24 | 30.31 | 61.63 | 0.507 | 0.492 |
| limit | `($row['code'] ?? 0) >= 400` | 28.79 | 30.14 | 42.02 | 0.685 | 0.717 |
| error | `($row['code'] ?? 0) >= 400 && ($row['code'] ?? 0) < 500` | 36.63 | 34.47 | 58.27 | 0.629 | 0.592 |
| either | `($row['role'] ?? '') === 'admin' \|\| ($row['role'] ?? '') === 'editor'` | 114.01 | 111.57 | 105.65 | 1.079 | 1.056 |
| pair | `$row['from'] === $row['to']` | 95.09 | 53.26 | 58.63 | 1.622 | 0.908 |
| changed | `$row['from'] !== $row['to']` | 93.69 | 49.33 | 58.40 | 1.604 | 0.845 |
| same | `$row['from'] == $row['to']` | 93.51 | 52.52 | 53.61 | 1.744 | 0.980 |
| names | `($row['role'] ?? '') === $row['from']` | 87.72 | 48.83 | 65.94 | 1.330 | 0.741 |
| both | `($row['role'] ?? '') !== ($row['alias'] ?? '')` | 98.02 | 44.24 | 80.31 | 1.220 | 0.551 |
| fields | `($row['role'] ?? '') == ($row['alias'] ?? '')` | 141.72 | 47.78 | 86.09 | 1.646 | 0.555 |
| copied | `($row['meta']['role'] ?? '') === ($row['role'] ?? '')` | 125.52 | 52.29 | 110.24 | 1.139 | 0.474 |
| amount | `($row['code'] ?? 0) !== $row['status']` | 43.54 | 38.00 | 74.33 | 0.586 | 0.511 |
| compare | `($row['code'] ?? 0) >= ($row['status'] ?? 0)` | 40.47 | 40.69 | 77.12 | 0.525 | 0.528 |
| allow | `in_array($row['role'] ?? '', ['admin', 'editor'], true)` | 79.26 | 33.54 | 54.84 | 1.445 | 0.612 |
| deny | `!in_array($row['role'] ?? 'guest', ['guest', 'other'], true)` | 80.89 | 33.03 | 60.47 | 1.338 | 0.546 |
| http | `in_array($row['code'] ?? 0, [200, 201, 204], true)` | 79.94 | 31.15 | 64.27 | 1.244 | 0.485 |
| member | `in_array($row['meta']['role'] ?? '', ['admin', 'user', 'editor'], true)` | 93.64 | 44.89 | 84.23 | 1.112 | 0.533 |
| strict | `in_array($row['num'] ?? '', ['0', '1', '2'], true)` | 71.50 | 41.82 | 59.62 | 1.199 | 0.701 |
| nullable | `in_array($row['role'] ?? null, [null, 'guest'], true)` | 153.07 | 33.07 | 95.75 | 1.599 | 0.345 |
| short | `($value ?? '') === 'user'` | 44.63 | 26.45 | 32.68 | 1.366 | 0.809 |
| defined | `($value ?? '') !== ''` | 42.41 | 22.25 | 30.72 | 1.381 | 0.724 |
| state | `($value ?? 0) === 404` | 42.47 | 23.64 | 28.64 | 1.483 | 0.825 |
| range | `($value ?? 0) >= 400` | 49.17 | 21.40 | 19.62 | 2.506 | 1.091 |
| any | `in_array($value ?? '', ['admin', 'editor'], true)` | 61.94 | 22.95 | 29.89 | 2.072 | 0.768 |
