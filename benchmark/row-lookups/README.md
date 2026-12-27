# Table lookups in loops

Each case builds 64 rows with roles, methods, status codes, quantities and
prices. Some keys miss, some buckets contain null or zero, and some keys
are decimal strings. Eleven cases iterate over a column of mixed values.
The first 24 cases add to an integer sum. The remaining 16 count matches.
Each case warms up for 500 batches.

For a plain array, the compiler can read a key from a mixed local or a
literal path into a row. It checks the key type and handles numeric strings
with Zend's key conversion. A successful probe can feed a checked integer
operation, comparison or presence test without copying the key. Literal
tables can use the request cache directly during this read. No pointer
survives a callback or a store. A missing bucket is distinct from a null
bucket for `array_key_exists`. The default field of `??` is read lazily.

The [runtime test](../../tests/compiler/array/row-lookups.phpt) covers
numeric strings, null, false, references, missing buckets, overloaded
offsets and exceptions. The [code generation test](../../phpunit/src/RowLookupTest.php)
checks the fast path and exclusions for computed keys and tables.

A separate diagnostic check found an existing difference on PHP 8.5.
For a direct missing-key read and a lookup through an absent row field,
both TypePHP builds omitted some undefined-key warnings and null-offset
deprecations emitted by Zend. The two TypePHP outputs were identical.
The timing cases use defined row fields and guard missing table entries.

## Reproduce

Set `BASELINE` to a checkout of `3250bb5c`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-lookups/workload.php -O2 --job 1 --build-dir build/lookups-before -o lookups-before
php bin/tpc.php benchmark/row-lookups/workload.php -O2 --job 1 --build-dir build/lookups-after -o lookups-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./lookups-before ./lookups-after --workload row-lookups --rounds 15 --iterations 31250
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
ldd ./lookups-before ./lookups-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 30 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.043 for
`equal`. The geometric mean of the time ratios changed from 1.493 to 0.767.

In this run 36 cases were faster than Zend and 39 were faster than the
previous compiler. The explicit integer cast (`cast`) took 1.8% longer
than before and remained at 0.860 times Zend's median.

Of the 19 earlier suites, 18 generated identical workload C++.
In [row-predicates](../row-predicates/README.md) only the lookup using
`isset($allowed[$row['kind']])` changed. Its ratio went from 1.312 to
0.742. All 24 checksums matched and all 24 cases met the 1.30 limit
over nine rounds of 15,625 batches.

| Case | Expression or condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| role | `$roles[$row['role']] ?? 0` | 70.51 | 33.27 | 67.28 | 1.048 | 0.494 |
| weight | `$roles[$row['role']] ?? 1` | 76.53 | 33.17 | 64.80 | 1.181 | 0.512 |
| code | `$codes[$row['code']] ?? 0` | 85.66 | 53.70 | 62.43 | 1.372 | 0.860 |
| packed | `$rates[$row['type']] ?? 0` | 73.09 | 36.32 | 48.75 | 1.499 | 0.745 |
| method | `$methods[$row['method']] ?? 0` | 92.72 | 38.06 | 62.23 | 1.490 | 0.612 |
| digit | `$rates[$row['num']] ?? 0` | 89.73 | 45.08 | 56.35 | 1.593 | 0.800 |
| nullable | `$allowed[$row['role']] ?? 0` | 95.41 | 36.00 | 56.25 | 1.696 | 0.640 |
| nested | `$roles[$row['meta']['role']] ?? 0` | 139.43 | 50.43 | 81.95 | 1.701 | 0.615 |
| fallback | `$roles[$row['role']] ?? $row['price']` | 94.23 | 42.23 | 69.41 | 1.358 | 0.608 |
| all | `$rates[$row['type']]` | 63.25 | 34.40 | 44.23 | 1.430 | 0.778 |
| literal | `['admin' => 3, 'editor' => 2, 'user' => 1][$row['role']] ?? 0` | 144.46 | 43.64 | 60.56 | 2.386 | 0.721 |
| list | `[1, 3, 5, 7, 9, 11, 13, 15, 17, 19][$row['type']]` | 85.43 | 43.14 | 46.20 | 1.849 | 0.934 |
| product | `$row['qty'] * ($roles[$row['role']] ?? 0)` | 153.10 | 47.88 | 90.14 | 1.698 | 0.531 |
| total | `($codes[$row['code']] ?? 1) + $row['qty']` | 168.34 | 73.31 | 94.23 | 1.786 | 0.778 |
| scale | `$rates[$row['type']] * $row['price']` | 143.94 | 51.04 | 72.26 | 1.992 | 0.706 |
| adjust | `($roles[$row['role']] ?? 0) - ($row['off'] ?? 0)` | 178.74 | 53.38 | 103.78 | 1.722 | 0.514 |
| cast | `(int)($roles[$row['role']] ?? 0)` | 60.44 | 61.52 | 71.50 | 0.845 | 0.860 |
| local | `$roles[$value] ?? 0` | 67.30 | 29.97 | 38.86 | 1.732 | 0.771 |
| numbers | `$codes[$value] ?? 1` | 75.56 | 33.36 | 34.57 | 2.185 | 0.965 |
| direct | `$rates[$value]` | 42.98 | 27.10 | 27.01 | 1.591 | 1.003 |
| key | `$rates[$value] ?? 0` | 70.38 | 32.12 | 39.23 | 1.794 | 0.819 |
| status | `$codes[$value] ?? 0` | 74.00 | 30.95 | 35.56 | 2.081 | 0.870 |
| http | `$methods[$value] ?? 1` | 67.83 | 25.72 | 37.69 | 1.800 | 0.682 |
| bonus | `$allowed[$value] ?? 2` | 63.70 | 24.81 | 38.73 | 1.645 | 0.641 |
| present | `if (isset($roles[$row['role']]))` | 59.82 | 35.25 | 46.51 | 1.286 | 0.758 |
| issetNull | `if (isset($allowed[$row['role']]))` | 62.73 | 33.69 | 46.38 | 1.353 | 0.726 |
| issetCode | `if (isset($codes[$row['code']]))` | 66.32 | 46.75 | 45.35 | 1.463 | 1.031 |
| exists | `if (array_key_exists($row['role'], $allowed))` | 58.10 | 33.10 | 46.79 | 1.242 | 0.707 |
| existsInt | `if (array_key_exists($row['code'], $codes))` | 64.10 | 48.99 | 47.12 | 1.360 | 1.040 |
| existsStr | `if (array_key_exists($row['num'], $rates))` | 55.16 | 41.20 | 51.67 | 1.067 | 0.797 |
| absent | `if (empty($allowed[$row['role']]))` | 58.04 | 45.20 | 49.06 | 1.183 | 0.921 |
| enabled | `if (!empty($roles[$row['role']]))` | 66.19 | 44.12 | 49.41 | 1.340 | 0.893 |
| greater | `if (($roles[$row['role']] ?? 0) >= 2)` | 104.39 | 42.77 | 57.94 | 1.802 | 0.738 |
| equal | `if (($codes[$row['code']] ?? 0) === 3)` | 111.16 | 61.51 | 58.98 | 1.885 | 1.043 |
| truth | `if ($allowed[$row['role']] ?? false)` | 76.82 | 42.05 | 59.01 | 1.302 | 0.713 |
| both | `if (isset($roles[$row['role']]) && $row['qty'] > 5)` | 79.24 | 57.96 | 60.64 | 1.307 | 0.956 |
| contains | `if (isset($roles[$value]))` | 31.73 | 23.89 | 28.65 | 1.108 | 0.834 |
| has | `if (array_key_exists($value, $allowed))` | 25.87 | 24.08 | 27.39 | 0.944 | 0.879 |
| filled | `if (!empty($allowed[$value]))` | 35.74 | 28.34 | 29.41 | 1.215 | 0.964 |
| valid | `if (($roles[$value] ?? 0) > 1)` | 73.09 | 29.95 | 37.27 | 1.961 | 0.804 |
