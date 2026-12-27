# Counting matches in mixed lists

These 40 cases scan 64 entries per batch, with 500 warm-up batches per
case. Samples include nulls, booleans, numbers, empty strings, numeric
strings, roles, empty arrays and nonempty arrays. The loop increments
a native integer for every match.

For a by-value loop over a dense array, the compiler can check the current
entry directly and update the counter and final loop variable once. It
recognizes strict scalar comparisons, truth and presence tests, short
lists of literals with strict `in_array`, and combinations using `!`,
`&&` and `||`. A string containing zero, numeric zero and false compare
differently under strict equality.

A hole, reference, possible destructor or integer overflow sends execution
to the regular iterator before any writes. For truth tests the same rule
applies to objects and NaNs so that casts and diagnostics occur at the
original iteration. The compiler keeps the ordinary loop for loose
comparisons, dynamic lists, key assignments and additional statements.

The [runtime fixture](../../tests/compiler/operator/list-filters.phpt)
checks intermediate counts and final values on dense, empty, sparse and
associative arrays, including references, objects and binary strings.
The [compiler test](../../phpunit/src/ListFilterTest.php) checks both
the generated guards and the limits on eligible expressions.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/list-filters/workload.php -O2 --job 1 --build-dir build/lists-before -o lists-before
php bin/tpc.php benchmark/list-filters/workload.php -O2 --job 1 --build-dir build/lists-after -o lists-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./lists-before ./lists-after --workload list-filters --rounds 15 --iterations 31250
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
ldd ./lists-before ./lists-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 7 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.396 for
`active`. The geometric mean of the time ratios changed from 1.117 to 0.142.

All 40 optimized medians were lower than the previous TypePHP and Zend
medians. For example, `in_array($value, [true, false], true)` took 1.87 ms
on the optimized binary, 95.64 ms before and 48.82 ms on Zend.

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| present | `isset($value)` | 14.95 | 1.61 | 15.88 | 0.941 | 0.101 |
| absent | `!isset($value)` | 14.97 | 1.62 | 13.39 | 1.118 | 0.121 |
| nil | `$value === null` | 15.65 | 1.55 | 12.29 | 1.274 | 0.127 |
| defined | `$value !== null` | 15.22 | 3.31 | 15.43 | 0.986 | 0.214 |
| yes | `$value === true` | 14.94 | 1.84 | 12.39 | 1.205 | 0.148 |
| no | `$value === false` | 14.83 | 1.52 | 12.77 | 1.161 | 0.119 |
| valid | `$value !== false` | 14.80 | 2.07 | 15.69 | 0.943 | 0.132 |
| active | `$value` | 20.44 | 5.97 | 15.09 | 1.355 | 0.396 |
| empty | `empty($value)` | 22.06 | 5.84 | 16.39 | 1.345 | 0.356 |
| filled | `!empty($value)` | 21.71 | 5.89 | 16.88 | 1.286 | 0.349 |
| not | `!$value` | 22.54 | 5.55 | 14.78 | 1.525 | 0.376 |
| zero | `$value === 0` | 17.72 | 3.10 | 14.01 | 1.265 | 0.221 |
| nonzero | `$value !== 0` | 16.82 | 3.24 | 15.13 | 1.112 | 0.214 |
| blank | `$value === ''` | 17.67 | 3.45 | 17.25 | 1.024 | 0.200 |
| visible | `$value !== ''` | 17.58 | 1.78 | 17.94 | 0.980 | 0.099 |
| textZero | `$value === '0'` | 19.33 | 1.70 | 16.04 | 1.205 | 0.106 |
| name | `$value === 'admin'` | 20.88 | 2.02 | 15.65 | 1.334 | 0.129 |
| reverse | `'admin' !== $value` | 20.97 | 2.19 | 18.32 | 1.144 | 0.119 |
| status | `$value === 200` | 17.21 | 2.17 | 14.62 | 1.177 | 0.148 |
| accepted | `$value === 200 \|\| $value === 201` | 18.69 | 2.19 | 20.11 | 0.929 | 0.109 |
| both | `$value !== null && $value !== false` | 15.57 | 2.78 | 20.54 | 0.758 | 0.135 |
| notBlank | `$value !== null && $value !== ''` | 17.76 | 2.37 | 22.84 | 0.777 | 0.104 |
| missing | `$value === null \|\| $value === ''` | 20.77 | 2.56 | 19.57 | 1.061 | 0.131 |
| exists | `isset($value) && $value !== ''` | 19.05 | 1.76 | 21.48 | 0.887 | 0.082 |
| strict | `$value !== false && $value !== 0 && $value !== '0'` | 25.64 | 2.50 | 25.30 | 1.013 | 0.099 |
| roles | `$value === 'editor' \|\| $value === 'admin'` | 27.00 | 2.38 | 24.18 | 1.117 | 0.099 |
| either | `$value === false \|\| $value === null \|\| $value === 0` | 20.15 | 2.67 | 21.45 | 0.939 | 0.125 |
| ints | `is_int($value) && $value !== 0` | 16.35 | 2.40 | 13.35 | 1.225 | 0.180 |
| text | `is_string($value) && $value !== ''` | 18.46 | 2.96 | 18.02 | 1.024 | 0.164 |
| flag | `is_bool($value) && $value` | 16.66 | 3.65 | 12.83 | 1.298 | 0.285 |
| list | `is_array($value) && !empty($value)` | 16.22 | 3.57 | 13.80 | 1.176 | 0.259 |
| simple | `is_scalar($value) && !is_bool($value)` | 16.95 | 2.00 | 18.27 | 0.928 | 0.110 |
| numbers | `is_numeric($value) && $value !== '0'` | 22.67 | 6.77 | 31.67 | 0.716 | 0.214 |
| keys | `(is_string($value) \|\| is_int($value)) && !empty($value)` | 24.77 | 5.00 | 19.24 | 1.287 | 0.260 |
| inStatus | `in_array($value, [200, 201, 204], true)` | 17.79 | 1.73 | 19.84 | 0.896 | 0.087 |
| inName | `in_array($value, ['editor', 'admin'], true)` | 18.24 | 2.29 | 20.89 | 0.873 | 0.110 |
| inBool | `in_array($value, [true, false], true)` | 95.64 | 1.87 | 48.82 | 1.959 | 0.038 |
| exclude | `!in_array($value, [null, false, ''], true)` | 95.70 | 2.85 | 56.85 | 1.683 | 0.050 |
| zeros | `in_array($value, [0, '0', false], true)` | 101.73 | 3.04 | 51.94 | 1.958 | 0.059 |
| inKey | `isset($value) && in_array($value, ['0', 0, 'admin'], true)` | 23.45 | 3.20 | 23.72 | 0.988 | 0.135 |
