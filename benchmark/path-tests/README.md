# String offsets and path conditions

The 40 cases count matching paths over batches of 64 strings. Inputs
include an empty string, the string zero, mixed-case names, slashes,
file extensions and whitespace. The first 30 cases read list elements.
The last ten read array fields, including nested, missing and null values.
Every case runs 500 warm-up batches before timing.

For a strict comparison such as `($row['path'][0] ?? '') === '/'`, the
compiler can test the byte directly when the receiver is a string and
the index is stable. Negative offsets count from the end. An out-of-bounds
offset under `??` selects the default. An ordinary read retains PHP's
diagnostics. The `empty` test treats the byte `'0'` as empty and a NUL
byte as nonempty. Fields on native array locals can use the same probes
as fields on mixed locals.

The [runtime fixture](../../tests/compiler/operator/path-tests.phpt)
checks strings, arrays, binary bytes, references, missing fields and
overloaded offsets. It also covers string comparisons and byte scans with
literal arguments on mixed locals. The [compiler test](../../phpunit/src/PathOffsetTest.php)
checks that side effects in offsets and computed defaults stay on the
ordinary path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/path-tests/workload.php -O2 --job 1 --build-dir build/paths-before -o paths-before
php bin/tpc.php benchmark/path-tests/workload.php -O2 --job 1 --build-dir build/paths-after -o paths-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./paths-before ./paths-after --workload path-tests --rounds 15 --iterations 31250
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
ldd ./paths-before ./paths-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 16 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.939 for
`exact`. The geometric mean of the time ratios changed from 1.101 to 0.574.

All 40 optimized medians were below Zend's. The 16 cases previously over
the threshold finished at or below 0.911 times Zend. For instance,
`!empty($value[0])` took 12.67 ms, down from 115.32 ms. Zend took 26.16 ms.
Seven cases increased relative to the previous TypePHP binary. The
largest increase was `strlen($value) === 5` (12.39 to 16.56 ms, versus
17.63 ms for Zend).

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| length | `strlen($value) > 0` | 12.56 | 12.29 | 18.81 | 0.668 | 0.653 |
| short | `strlen($value) <= 4` | 13.27 | 12.65 | 18.03 | 0.736 | 0.702 |
| exact | `strlen($value) === 5` | 12.39 | 16.56 | 17.63 | 0.703 | 0.939 |
| bounded | `strlen($value) >= 3 && strlen($value) <= 10` | 15.15 | 18.60 | 21.48 | 0.705 | 0.866 |
| first | `isset($value[0])` | 15.90 | 16.60 | 23.73 | 0.670 | 0.700 |
| index | `isset($value[3])` | 14.36 | 16.68 | 22.51 | 0.638 | 0.741 |
| last | `isset($value[-1])` | 17.94 | 18.99 | 24.22 | 0.741 | 0.784 |
| filled | `!empty($value[0])` | 115.32 | 12.67 | 26.16 | 4.408 | 0.484 |
| head | `($value[0] ?? '') === '/'` | 133.18 | 19.51 | 42.06 | 3.167 | 0.464 |
| digit | `($value[0] ?? '') !== '0'` | 134.97 | 21.33 | 43.62 | 3.094 | 0.489 |
| tail | `($value[-1] ?? '') === '/'` | 150.16 | 19.91 | 43.09 | 3.485 | 0.462 |
| second | `($value[1] ?? '') === 'd'` | 132.34 | 21.51 | 42.93 | 3.083 | 0.501 |
| guard | `$value !== '' && $value[0] === '/'` | 23.34 | 23.89 | 45.23 | 0.516 | 0.528 |
| end | `$value !== '' && $value[-1] === '/'` | 25.89 | 25.12 | 48.03 | 0.539 | 0.523 |
| issetHead | `isset($value[0]) && $value[0] === '/'` | 23.53 | 25.77 | 48.31 | 0.487 | 0.534 |
| size | `strlen($value) > 2 && $value[2] === '-'` | 20.75 | 16.39 | 36.76 | 0.564 | 0.446 |
| prefix | `str_starts_with($value, '/')` | 25.85 | 25.83 | 35.40 | 0.730 | 0.730 |
| suffix | `str_ends_with($value, '.php')` | 26.71 | 23.80 | 37.58 | 0.711 | 0.633 |
| contains | `str_contains($value, '/')` | 32.53 | 27.25 | 42.97 | 0.757 | 0.634 |
| token | `str_contains($value, 'id')` | 33.75 | 30.28 | 43.64 | 0.773 | 0.694 |
| starts | `strpos($value, '/') === 0` | 26.54 | 25.04 | 47.51 | 0.559 | 0.527 |
| find | `strpos($value, 'id') !== false` | 33.16 | 31.12 | 44.57 | 0.744 | 0.698 |
| missing | `strpos($value, '/') === false` | 30.63 | 28.90 | 46.55 | 0.658 | 0.621 |
| match | `stripos($value, 'user') !== false` | 41.23 | 39.64 | 59.41 | 0.694 | 0.667 |
| slice | `substr($value, 0, 1) === '/'` | 20.23 | 17.82 | 56.83 | 0.356 | 0.314 |
| negative | `substr($value, -1) === '/'` | 27.38 | 22.06 | 49.79 | 0.550 | 0.443 |
| extension | `substr($value, -4) === '.php'` | 24.45 | 22.72 | 68.79 | 0.355 | 0.330 |
| nonblank | `trim($value) !== ''` | 22.37 | 15.19 | 46.25 | 0.484 | 0.328 |
| lower | `strtolower($value) === 'admin'` | 19.25 | 15.17 | 56.31 | 0.342 | 0.269 |
| casefold | `strcasecmp($value, 'admin') === 0` | 60.24 | 24.27 | 39.22 | 1.536 | 0.619 |
| path | `($row['text'][0] ?? '') === '/'` | 205.63 | 39.61 | 65.01 | 3.163 | 0.609 |
| finish | `($row['text'][-1] ?? '') === '/'` | 218.75 | 39.45 | 66.65 | 3.282 | 0.592 |
| part | `isset($row['text'][3])` | 167.77 | 31.51 | 48.69 | 3.445 | 0.647 |
| notEmpty | `!empty($row['text'][0])` | 185.84 | 34.05 | 46.43 | 4.003 | 0.733 |
| guarded | `isset($row['text'][0]) && $row['text'][0] === '/'` | 232.47 | 47.64 | 82.65 | 2.813 | 0.576 |
| safe | `$row['text'] !== '' && $row['text'][0] === '/'` | 100.69 | 51.91 | 75.34 | 1.337 | 0.689 |
| limit | `strlen($row['text']) > 2 && $row['text'][2] === '-'` | 93.06 | 57.23 | 62.79 | 1.482 | 0.911 |
| optional | `($row['note'][0] ?? '') === '/'` | 182.70 | 44.61 | 75.18 | 2.430 | 0.593 |
| default | `($row['note'][-1] ?? '') !== '/'` | 208.97 | 44.07 | 77.12 | 2.710 | 0.571 |
| nested | `($row['meta']['text'][0] ?? '') === '/'` | 274.54 | 47.93 | 87.08 | 3.153 | 0.550 |
