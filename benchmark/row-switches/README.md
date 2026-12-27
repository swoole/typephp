# Switch statements on mixed values

Each timed call builds 64 rows with status codes, categories, roles, HTTP
methods, numeric strings and mixed identifiers. The first 24 cases read
rows. The final eight traverse columns extracted with `array_column`.
Every case warms up for 500 batches. Branches add a weight or an integer
field to a running total.

Inside loops the compiler can select a case directly for a mixed local
or a literal path into one row. It tests labels in source order, preserving
duplicate labels and the position of `default`. Integer, boolean and
non-numeric string labels can use direct comparisons when the input type
permits. Numeric strings use Zend's numeric parser. Other values retain
PHP loose comparison semantics. Dynamic labels keep their original
evaluation order.

The [runtime tests](../../tests/compiler/switch/row-switches.phpt)
cover loose equality, grouped and duplicate labels, references, callbacks,
warnings and default placement. A [lifetime test](../../tests/compiler/switch/row-switch-lifetime.phpt)
checks object release on normal and exceptional exits.
The [code generation test](../../phpunit/src/RowSwitchTest.php)
checks which operands qualify for direct dispatch.

## Reproduce

Set `BASELINE` to a checkout of `0b205ee5`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-switches/workload.php -O2 --job 1 --build-dir build/switches-before -o switches-before
php bin/tpc.php benchmark/row-switches/workload.php -O2 --job 1 --build-dir build/switches-after -o switches-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./switches-before ./switches-after --workload row-switches --rounds 15 --iterations 31250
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
ldd ./switches-before ./switches-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 23 of 32 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.137 for
`coalesce`. The geometric mean of the time ratios changed from 1.761 to 0.608.

The optimized program ran faster than Zend in 30 cases. The only
case slower than the previous build was `coalesce`, which rose from
58.74 to 64.21 ms. Its computed subject uses the existing comparison
path. The cause of the timing difference has not been isolated.

The baseline ratio for `optional` rounds to 1.300 in the table. Its
102.88 ms median exceeded 1.30 times Zend's 79.11 ms median. The
optimized median was 66.90 ms.

Regenerating the C++ workloads for all 18 previous suites produced
byte-for-byte identical files.

The arrows show each group of labels and the amount added on a match.

| Case | Subject | Labels → increment | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | --- | ---: | ---: | ---: | ---: | ---: |
| code | `$row['code']` | `200 → 1` | 43.75 | 35.38 | 45.19 | 0.968 | 0.783 |
| status | `$row['code']` | `200 → 1 / 404 → 2 / 500 → 3 / default → 4` | 71.85 | 33.45 | 50.54 | 1.422 | 0.662 |
| group | `$row['code']` | `200, 201, 204 → 1 / 400, 404 → 2 / default → 3` | 78.11 | 32.03 | 67.96 | 1.149 | 0.471 |
| dense | `$row['type']` | `0 → 1 / 1 → 2 / 2 → 3 / 3 → 4 / 4 → 5 / 5 → 6 / 6 → 7 / default → 8` | 91.48 | 35.16 | 54.43 | 1.681 | 0.646 |
| sparse | `$row['code']` | `100 → 1 / 200 → 2 / 201 → 3 / 204 → 4 / 400 → 5 / 401 → 6 / 403 → 7 / 404 → 8 / 500 → 9 / default → 10` | 102.73 | 36.17 | 67.26 | 1.528 | 0.538 |
| early | `$row['code']` | `default → 1 / 200, 201 → 2 / 404 → 3` | 66.90 | 36.77 | 53.45 | 1.252 | 0.688 |
| multi | `$row['type']` | `0, 1, 2 → 1 / 3, 4, 5 → 2 / 6, 7, 8 → 3` | 91.78 | 33.05 | 57.25 | 1.603 | 0.577 |
| quantity | `$row['code']` | `200, 201 → $row['qty'] / 404 → $row['price'] / default → 3` | 79.54 | 46.98 | 72.67 | 1.095 | 0.646 |
| role | `$row['role']` | `'admin' → 1` | 73.69 | 31.88 | 41.55 | 1.773 | 0.767 |
| roles | `$row['role']` | `'admin' → 1 / 'editor' → 2 / 'user' → 3 / default → 4` | 142.61 | 31.32 | 60.11 | 2.372 | 0.521 |
| staff | `$row['role']` | `'admin', 'editor' → 1 / 'guest', 'user' → 2 / default → 3` | 155.30 | 34.78 | 68.97 | 2.252 | 0.504 |
| method | `$row['method']` | `'GET' → 1 / 'POST' → 2 / 'PUT' → 3 / 'DELETE' → 4 / 'PATCH' → 5 / default → 6` | 163.89 | 31.28 | 62.43 | 2.625 | 0.501 |
| verbs | `$row['method']` | `'GET', 'HEAD' → 1 / 'POST', 'PUT', 'PATCH' → 2 / 'DELETE' → 3 / default → 4` | 170.33 | 30.87 | 68.81 | 2.475 | 0.449 |
| letters | `$row['key']` | `'a' → 1 / 'b' → 2 / 'c' → 3 / 'x' → 4 / default → 5` | 155.87 | 30.92 | 69.47 | 2.244 | 0.445 |
| nested | `$row['meta']['role']` | `'admin' → 1 / 'user' → 2 / default → 3` | 149.91 | 42.32 | 82.00 | 1.828 | 0.516 |
| price | `$row['role']` | `'admin' → $row['qty'] / 'editor' → $row['price'] / default → 3` | 121.85 | 37.93 | 62.67 | 1.944 | 0.605 |
| numeric | `$row['num']` | `'0' → 1 / '1' → 2 / '2' → 3 / default → 4` | 226.73 | 62.75 | 134.93 | 1.680 | 0.465 |
| numbers | `$row['num']` | `0 → 1 / 1 → 2 / 2 → 3 / default → 4` | 185.75 | 66.93 | 150.64 | 1.233 | 0.444 |
| loose | `$row['id']` | `0 → 1 / 1 → 2 / 2 → 3 / default → 4` | 131.74 | 60.85 | 111.80 | 1.178 | 0.544 |
| strings | `$row['id']` | `'0' → 1 / '1' → 2 / '2' → 3 / default → 4` | 151.02 | 61.44 | 106.28 | 1.421 | 0.578 |
| optional | `$row['off']` | `null → 1 / 1, 2 → 2 / default → 3` | 102.88 | 66.90 | 79.11 | 1.300 | 0.846 |
| active | `$row['active']` | `true → 1 / false → 2` | 84.80 | 26.43 | 81.79 | 1.037 | 0.323 |
| coalesce | `$row['off'] ?? 0` | `0 → 1 / 1 → 2 / default → 3` | 58.74 | 64.21 | 56.49 | 1.040 | 1.137 |
| range | `true` | `$row['qty'] > 15 → 1 / $row['qty'] > 5 → 2 / default → 3` | 64.75 | 57.75 | 52.07 | 1.243 | 1.109 |
| codes | `$value` | `200 → 1 / 404 → 2 / 500 → 3 / default → 4` | 54.49 | 18.58 | 23.36 | 2.333 | 0.795 |
| accepted | `$value` | `200, 201, 204 → 1 / 400, 404 → 2 / default → 3` | 64.85 | 22.66 | 27.65 | 2.346 | 0.820 |
| types | `$value` | `0 → 1 / 1 → 2 / 2 → 3 / 3 → 4 / 4 → 5 / 5 → 6 / 6 → 7 / default → 8` | 85.32 | 18.55 | 27.44 | 3.109 | 0.676 |
| words | `$value` | `'admin' → 1 / 'editor' → 2 / 'user' → 3 / default → 4` | 122.66 | 21.23 | 31.00 | 3.957 | 0.685 |
| routes | `$value` | `'GET' → 1 / 'POST' → 2 / 'PUT' → 3 / 'DELETE' → 4 / 'PATCH' → 5 / default → 6` | 141.77 | 22.97 | 36.51 | 3.883 | 0.629 |
| chars | `$value` | `'a' → 1 / 'b' → 2 / 'c' → 3 / 'x' → 4 / default → 5` | 130.79 | 23.74 | 33.46 | 3.909 | 0.710 |
| ids | `$value` | `0 → 1 / 1 → 2 / 2 → 3 / default → 4` | 117.39 | 48.24 | 79.60 | 1.475 | 0.606 |
| flags | `$value` | `true → 1 / false → 2` | 71.46 | 18.62 | 39.22 | 1.822 | 0.475 |
