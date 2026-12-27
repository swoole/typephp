# Conditional arithmetic on array rows

Each case traverses 64 rows per batch. The data includes boolean flags,
zero and negative stock levels, nullable discounts and nested quantities.
The first 40 cases add the selected value to a running total. The last
eight count matches. Each case warms up for 500 batches.

The compiler can test fields, evaluate the selected branch and consume
the resulting integer in arithmetic, comparisons or calls such as
`intdiv`. It only probes literal paths on a single local row. The checks
run in source order, including short circuiting. A failed probe or an
overflow leaves the accumulator unchanged and runs the ordinary expression.
For a mixed offset, the ordinary shorthand `?:` reads the value once
without first asking `ArrayAccess::offsetExists()`.

The [runtime test](../../tests/compiler/operator/row-choices.phpt) covers
overloaded offsets, references, unselected branches, strict null comparisons,
numeric strings and overflow. The [diagnostics test](../../tests/compiler/operator/row-choice-diagnostics.phpt)
checks warnings for absent keys in strict null tests and shorthand selections.
The [code generation test](../../phpunit/src/RowChoiceTest.php)
also checks rejection of dynamic keys, different receivers and side effects.

## Reproduce

Set `BASELINE` to a checkout of `647ba11e`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-choices/workload.php -O2 --job 1 --build-dir build/choices-before -o choices-before
php bin/tpc.php benchmark/row-choices/workload.php -O2 --job 1 --build-dir build/choices-after -o choices-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./choices-before ./choices-after --workload row-choices --rounds 15 --iterations 31250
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
ldd ./choices-before ./choices-after
```

## Earlier workloads

All 536 checksums from the previous 16 workloads matched the baseline.
After normalizing project names, 12 workloads generated identical C++.
For the four that changed, nine rounds of 15,625 batches per case gave
the following highest ratios against Zend.

| Workload | Cases | Highest ratio | Case |
| --- | ---: | ---: | --- |
| row-predicates | 24 | 1.224 | lookup |
| integer-fields | 48 | 0.994 | enabled |
| nested-fields | 48 | 1.118 | positive |
| column-fields | 48 | 1.034 | first |

The largest increase over the previous build was `exists` in row-predicates.
Its median rose from 12.25 to 16.09 ms, compared with 17.38 ms for Zend.
This run does not establish the cause of the increase.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 22 of 48 cases exceeded the 1.30 threshold. All checksums
matched across the three engines. The highest optimized ratio was 1.207
for the `regular` case.

The geometric mean of the 48 time ratios fell from 1.276 to 0.720.
In 43 cases the new executable ran faster than Zend. Nine medians were
higher than the previous TypePHP build, with the largest relative increase
in `flag` (7.7%). All 22 cases above the original threshold finished
within 1.01 times Zend's median.

| Case | Expression or condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| flag | `$row['active'] ? 1 : 0` | 28.69 | 30.91 | 37.23 | 0.771 | 0.830 |
| select | `$row['active'] ? $row['qty'] : 0` | 48.24 | 35.48 | 51.31 | 0.940 | 0.691 |
| either | `$row['active'] ? $row['qty'] : $row['stock']` | 55.48 | 39.22 | 54.06 | 1.026 | 0.726 |
| negate | `!$row['active'] ? 0 : $row['qty']` | 48.71 | 47.47 | 50.09 | 0.972 | 0.948 |
| amount | `$row['active'] ? $row['qty'] * $row['price'] : 0` | 81.62 | 47.23 | 61.86 | 1.319 | 0.763 |
| sign | `$row['active'] ? $row['qty'] : -$row['qty']` | 59.27 | 41.13 | 55.76 | 1.063 | 0.738 |
| positive | `$row['stock'] > 0 ? $row['stock'] : 0` | 60.09 | 38.48 | 55.04 | 1.092 | 0.699 |
| cap | `$row['qty'] > 10 ? 10 : $row['qty']` | 52.15 | 37.26 | 51.92 | 1.004 | 0.718 |
| less | `$row['qty'] < $row['stock'] ? $row['qty'] : $row['stock']` | 117.51 | 55.23 | 74.86 | 1.570 | 0.738 |
| diff | `$row['qty'] > $row['stock'] ? $row['qty'] - $row['stock'] : 0` | 136.07 | 58.15 | 85.05 | 1.600 | 0.684 |
| ratio | `$row['qty'] >= 10 ? $row['price'] * 2 : $row['price']` | 76.27 | 41.64 | 59.73 | 1.277 | 0.697 |
| strict | `$row['qty'] === 1 ? $row['price'] : 0` | 42.29 | 28.37 | 58.68 | 0.721 | 0.483 |
| neq | `$row['qty'] !== 0 ? $row['price'] : 0` | 58.96 | 39.45 | 63.15 | 0.934 | 0.625 |
| mask | `($row['flags'] & 1) ? $row['qty'] : 0` | 55.56 | 31.17 | 62.78 | 0.885 | 0.496 |
| bits | `($row['flags'] & 6) === 2 ? $row['qty'] * $row['price'] : 0` | 99.33 | 40.46 | 70.43 | 1.410 | 0.574 |
| mod | `$row['qty'] % 2 === 0 ? $row['qty'] : 0` | 92.28 | 37.07 | 83.86 | 1.100 | 0.442 |
| isset | `isset($row['off']) ? $row['off'] : 0` | 47.52 | 47.55 | 48.08 | 0.988 | 0.989 |
| fallback | `isset($row['off']) ? $row['off'] : $row['price']` | 49.82 | 52.95 | 50.93 | 0.978 | 1.039 |
| nullable | `$row['off'] !== null ? $row['off'] : $row['price']` | 58.84 | 39.82 | 61.63 | 0.955 | 0.646 |
| missing | `$row['off'] === null ? $row['price'] : $row['price'] - $row['off']` | 96.78 | 47.29 | 72.22 | 1.340 | 0.655 |
| truth | `$row['off'] ? $row['qty'] : $row['stock']` | 63.90 | 48.58 | 60.74 | 1.052 | 0.800 |
| shorthand | `$row['stock'] ?: $row['price']` | 133.34 | 31.87 | 50.55 | 2.638 | 0.630 |
| elvis | `$row['qty'] ?: 1` | 130.84 | 30.05 | 47.76 | 2.740 | 0.629 |
| discount | `$row['active'] ? ($row['off'] ?? 0) : 0` | 60.82 | 39.27 | 68.91 | 0.883 | 0.570 |
| optional | `($row['off'] ?? 0) > 1 ? $row['qty'] : 0` | 99.27 | 38.19 | 66.71 | 1.488 | 0.572 |
| stock | `$row['active'] && $row['stock'] > 0 ? $row['qty'] : 0` | 72.49 | 45.34 | 62.27 | 1.164 | 0.728 |
| empty | `!empty($row['off']) ? $row['off'] : 0` | 55.93 | 56.28 | 52.34 | 1.069 | 1.075 |
| category | `$row['kind'] === 'sale' ? $row['price'] : 0` | 55.56 | 59.09 | 57.63 | 0.964 | 1.025 |
| regular | `$row['kind'] !== 'sale' ? $row['qty'] * $row['price'] : 0` | 89.25 | 91.56 | 75.88 | 1.176 | 1.207 |
| deep | `$row['active'] ? $row['meta']['qty'] : 1` | 68.75 | 44.94 | 63.26 | 1.087 | 0.710 |
| scaled | `($row['active'] ? $row['qty'] : $row['stock']) * $row['price']` | 152.52 | 58.80 | 72.68 | 2.098 | 0.809 |
| extra | `$row['price'] + ($row['active'] ? $row['qty'] : 0)` | 148.53 | 52.29 | 74.74 | 1.987 | 0.700 |
| deduct | `$row['price'] - ($row['off'] ?? 0)` | 35.76 | 37.10 | 73.88 | 0.484 | 0.502 |
| absolute | `abs($row['active'] ? $row['stock'] : $row['qty'])` | 132.56 | 53.25 | 68.30 | 1.941 | 0.780 |
| bound | `max(0, $row['active'] ? $row['stock'] : $row['qty'])` | 145.59 | 53.05 | 73.35 | 1.985 | 0.723 |
| divide | `intdiv($row['active'] ? $row['qty'] : $row['price'], 2)` | 152.37 | 43.72 | 92.18 | 1.653 | 0.474 |
| pages | `intdiv(($row['active'] ? $row['qty'] : $row['price']) + 9, 10)` | 178.40 | 42.75 | 95.57 | 1.867 | 0.447 |
| round | `($row['active'] ? $row['qty'] : $row['stock']) & 7` | 126.12 | 41.15 | 59.76 | 2.111 | 0.689 |
| multi | `$row['active'] ? ($row['stock'] > 0 ? $row['stock'] : 0) : $row['qty']` | 77.90 | 49.69 | 72.08 | 1.081 | 0.689 |
| special | `$row['active'] ? $row['price'] : ($row['kind'] === 'sale' ? $row['qty'] : 0)` | 63.93 | 67.34 | 68.04 | 0.940 | 0.990 |
| test | `if (($row['active'] ? $row['qty'] : $row['stock']) > 5)` | 92.33 | 52.01 | 51.62 | 1.789 | 1.007 |
| below | `if ($row['qty'] * $row['price'] < 100)` | 98.15 | 51.14 | 55.89 | 1.756 | 0.915 |
| enough | `if ($row['stock'] - $row['qty'] >= 0)` | 111.79 | 45.63 | 55.88 | 2.000 | 0.816 |
| limit | `if ($row['qty'] + $row['price'] > $row['stock'])` | 133.15 | 60.95 | 70.30 | 1.894 | 0.867 |
| valid | `if ($row['qty'] % 3 !== 0)` | 36.74 | 39.12 | 67.53 | 0.544 | 0.579 |
| cheap | `if ($row['price'] - ($row['off'] ?? 0) < 4)` | 133.63 | 49.45 | 66.33 | 2.015 | 0.746 |
| both | `if ($row['active'] && $row['qty'] * $row['price'] > 40)` | 89.86 | 60.84 | 62.39 | 1.440 | 0.975 |
| total | `if ($row['qty'] * $row['price'] + ($row['off'] ?? 0) >= 100)` | 175.67 | 62.41 | 86.72 | 2.026 | 0.720 |
