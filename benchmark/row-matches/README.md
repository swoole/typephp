# Literal match expressions in loops

Each timed call builds 64 rows with status codes, quantities, roles, HTTP
methods and mixed identifiers. Eight cases iterate directly over values
taken from a column. That input distinguishes numeric strings from integers,
booleans and null. The first 32 cases sum the selected results. The final
eight count matching rows. Each case warms up for 500 batches.

For a mixed local or a literal path into one row, the compiler can check
the subject's type and compare it directly with literal labels. It records
the first matching arm before running any arm code. A dynamic condition
keeps the ordered comparison path. The original default and exception
handling still apply. The arithmetic path can use the selected integer
directly after checking the operands and overflow. A failed check leaves
the accumulator unchanged and the original expression runs once.

The [runtime test](../../tests/compiler/control_flow/row-matches.phpt)
covers strict comparisons, duplicate labels, references, lazy arms, nested
reads, warning handlers, overflow, exceptions and overloaded offsets.
The [code generation test](../../phpunit/src/RowMatchTest.php) checks both
the optimized path and fallback for dynamic offsets and conditions.

## Reproduce

Set `BASELINE` to a checkout of `4a175aee`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-matches/workload.php -O2 --job 1 --build-dir build/matches-before -o matches-before
php bin/tpc.php benchmark/row-matches/workload.php -O2 --job 1 --build-dir build/matches-after -o matches-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./matches-before ./matches-after --workload row-matches --rounds 15 --iterations 31250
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
ldd ./matches-before ./matches-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 25 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.046 for
`coalesce`. The geometric mean of the time ratios changed from 1.328 to 0.580.

The optimized executable ran faster than Zend in 39 cases. The two
cases with higher medians than the baseline were `coalesce` (68.60 to
72.72 ms) and `range` (52.10 to 69.75 ms). Neither expression uses
the new literal dispatch. `coalesce` has a computed subject and `range`
uses comparisons as its labels. When built separately as a two-case
control, both compilers produced byte-identical C++ and executables.
The slower timings did not recur in the isolated run. The table retains
the original measurements from the complete workload.

The C++ workload files from all 17 earlier benchmark suites were
byte-for-byte identical when regenerated with these compiler changes.

| Case | Expression or condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| code | `match ($row['code']) { 200 => 1, default => 0 }` | 65.84 | 34.84 | 56.69 | 1.161 | 0.615 |
| status | `match ($row['code']) { 200 => 1, 404 => 2, 500 => 3, default => 0 }` | 87.92 | 36.40 | 61.77 | 1.423 | 0.589 |
| group | `match ($row['code']) { 200, 201, 204 => 1, 400, 404 => 2, default => 3 }` | 102.06 | 40.02 | 67.81 | 1.505 | 0.590 |
| dense | `match ($row['type']) { 0 => 10, 1 => 12, 2 => 16, 3 => 22, 4 => 28, 5 => 30, 6 => 42, default => 1 }` | 112.51 | 31.08 | 58.22 | 1.933 | 0.534 |
| sparse | `match ($row['code']) { 100 => 1, 200 => 2, 201 => 3, 204 => 4, 400 => 5, 401 => 6, 403 => 7, 404 => 8, 500 => 9, default => 0 }` | 125.24 | 41.39 | 70.97 | 1.765 | 0.583 |
| choice | `match ($row['type']) { 0 => $row['qty'], 1 => $row['price'], default => 0 }` | 100.47 | 39.44 | 63.17 | 1.590 | 0.624 |
| defaulted | `match ($row['code']) { 500 => 0, 404 => 1, default => $row['qty'] }` | 113.05 | 56.36 | 77.65 | 1.456 | 0.726 |
| weighted | `match ($row['type']) { 0, 1 => $row['qty'] * $row['price'], 2 => $row['qty'], default => 0 }` | 126.87 | 41.40 | 69.55 | 1.824 | 0.595 |
| role | `match ($row['role']) { 'admin' => 2, default => 1 }` | 66.51 | 31.97 | 49.13 | 1.354 | 0.651 |
| roles | `match ($row['role']) { 'admin' => 3, 'editor' => 2, 'user' => 1, default => 0 }` | 88.52 | 34.23 | 62.29 | 1.421 | 0.550 |
| staff | `match ($row['role']) { 'admin', 'editor' => 5, 'guest', 'user' => 1, default => 0 }` | 87.08 | 38.70 | 71.27 | 1.222 | 0.543 |
| method | `match ($row['method']) { 'GET' => 1, 'POST' => 2, 'PUT' => 3, 'DELETE' => 4, 'PATCH' => 5, default => 0 }` | 90.10 | 36.01 | 77.61 | 1.161 | 0.464 |
| letters | `match ($row['key']) { 'a' => 3, 'b' => 7, 'c' => 8, 'x' => 1, default => 0 }` | 93.89 | 31.01 | 71.44 | 1.314 | 0.434 |
| numeric | `match ($row['id']) { '0' => 1, '1' => 2, '2' => 3, default => 4 }` | 88.95 | 34.23 | 61.38 | 1.449 | 0.558 |
| strict | `match ($row['id']) { 0 => 1, '0' => 2, false => 3, null => 4, default => 0 }` | 94.83 | 34.41 | 69.10 | 1.372 | 0.498 |
| active | `match ($row['active']) { true => 7, false => 2, default => 0 }` | 68.83 | 33.80 | 51.46 | 1.337 | 0.657 |
| optional | `match ($row['off']) { null => 0, 0 => 1, 1, 2 => 2, default => 3 }` | 92.99 | 41.71 | 84.49 | 1.101 | 0.494 |
| coalesce | `match ($row['off'] ?? 0) { 0 => 0, 1 => 2, default => 4 }` | 68.60 | 72.72 | 69.54 | 0.987 | 1.046 |
| nested | `match ($row['meta']['role']) { 'admin' => 1, 'user' => 2, default => 0 }` | 109.12 | 42.83 | 88.98 | 1.226 | 0.481 |
| quantity | `match ($row['role']) { 'admin' => $row['qty'], 'editor' => $row['price'], default => 1 }` | 112.12 | 39.69 | 75.56 | 1.484 | 0.525 |
| rate | `$row['qty'] * match ($row['role']) { 'admin' => 5, 'editor' => 3, default => 1 }` | 128.48 | 48.53 | 99.50 | 1.291 | 0.488 |
| total | `match ($row['code']) { 404, 500 => 0, default => 2 } + $row['price']` | 131.14 | 58.32 | 99.65 | 1.316 | 0.585 |
| divisor | `intdiv(match ($row['code']) { 200 => 10, 201 => 5, default => 0 }, 2)` | 71.51 | 47.08 | 116.13 | 0.616 | 0.405 |
| range | `match (true) { $row['qty'] > 15 => 3, $row['qty'] > 5 => 2, default => 1 }` | 52.10 | 69.75 | 74.57 | 0.699 | 0.935 |
| codes | `match ($value) { 200 => 1, 404 => 2, 500 => 3, default => 0 }` | 38.03 | 18.70 | 31.41 | 1.211 | 0.595 |
| accepted | `match ($value) { 200, 201, 204 => 1, default => 0 }` | 41.98 | 15.77 | 33.23 | 1.263 | 0.475 |
| types | `match ($value) { 0 => 1, 1 => 3, 2 => 6, 3 => 9, 4 => 12, 5 => 18, default => 0 }` | 67.26 | 18.60 | 32.71 | 2.057 | 0.569 |
| words | `match ($value) { 'admin' => 5, 'editor' => 2, 'user' => 1, default => 0 }` | 46.60 | 21.09 | 35.93 | 1.297 | 0.587 |
| verbs | `match ($value) { 'GET', 'HEAD' => 1, 'POST', 'PUT' => 2, 'DELETE' => 3, default => 0 }` | 55.09 | 20.66 | 41.13 | 1.339 | 0.502 |
| strings | `match ($value) { 'a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, default => 0 }` | 56.44 | 17.94 | 39.77 | 1.419 | 0.451 |
| mixed | `match ($value) { false => 1, null => 2, 0 => 3, '0' => 4, default => 0 }` | 44.81 | 17.66 | 36.52 | 1.227 | 0.484 |
| enabled | `match ($value) { true => 1, false => 2, default => 3 }` | 27.80 | 16.13 | 26.50 | 1.049 | 0.609 |
| success | `if (match ($row['code']) { 200, 201, 204 => true, default => false })` | 80.46 | 38.91 | 70.03 | 1.149 | 0.556 |
| error | `if (match ($row['code']) { 400, 403, 404, 500 => true, default => false })` | 102.90 | 42.43 | 57.39 | 1.793 | 0.739 |
| read | `if (match ($row['method']) { 'GET', 'HEAD' => true, default => false })` | 79.26 | 34.94 | 57.20 | 1.386 | 0.611 |
| modify | `if (match ($row['method']) { 'POST', 'PUT', 'PATCH', 'DELETE' => true, default => false })` | 93.09 | 35.41 | 65.74 | 1.416 | 0.539 |
| allowed | `if (match ($row['role']) { 'admin', 'editor' => true, default => false })` | 76.18 | 34.07 | 57.04 | 1.336 | 0.597 |
| ignore | `if (match ($row['type']) { 0, 1, 2 => false, default => true })` | 80.33 | 32.84 | 55.76 | 1.441 | 0.589 |
| level | `if (match ($row['role']) { 'admin' => 3, 'editor' => 2, default => 1 } >= 2)` | 79.78 | 36.22 | 55.49 | 1.438 | 0.653 |
| access | `if (match ($row['type']) { 0 => $row['active'], default => false })` | 79.82 | 48.89 | 51.66 | 1.545 | 0.946 |
