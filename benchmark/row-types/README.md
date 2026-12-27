# Type checks in row and list loops

Each case counts matches in batches of 64 values. The samples include
integer and float zeros, numeric and ordinary strings, booleans, nulls,
empty arrays, lists and maps. The first 30 cases read rows. The last ten
loop over the mixed values extracted from those rows. Each timed case
starts after 500 warm-up batches.

The compiler can test nested fields and fields with a literal default
without creating a PHP value for the argument. A failed probe evaluates
the original expression, including offset handlers and diagnostics.

When the only loop action increments a native integer on a type match,
a dense list can be scanned before writing the count and the final
loop value. Empty lists leave both locals unchanged. A reference, hole,
possible destructor or overflow sends execution to the ordinary iterator
before any write. If the previous target already holds the same array,
object or resource as the final element, the list keeps it alive.

The later [record mapping run](../map-records/README.md) also tested
compound conditions on the same field. A dense scan can share one read
between two type tests, or between a type test and a guarded integer or
array size comparison. Missing fields and overloaded offsets still use
the ordinary short-circuit expression. The table below records the
original run. See the linked report for the follow-up measurements.

The [runtime fixture](../../tests/compiler/operator/row-types.phpt)
checks the final target and counter, references, holes, object release,
overloaded offsets, exceptions and short-circuiting. The [code generation
test](../../phpunit/src/RowTypeTest.php) also checks that loops with key
writes, extra effects or a different predicate argument keep their cursor.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-types/workload.php -O2 --job 1 --build-dir build/types-before -o types-before
php bin/tpc.php benchmark/row-types/workload.php -O2 --job 1 --build-dir build/types-after -o types-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./types-before ./types-after --workload row-types --rounds 15 --iterations 31250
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
ldd ./types-before ./types-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 3 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.239 for
`list`. The geometric mean of the time ratios changed from 0.993 to 0.574.

The three cases initially over the threshold finished at 0.127–0.130
times Zend. The nested null check went from 62.84 to 43.20 ms. Thirteen
medians increased relative to the old TypePHP binary. The largest relative
increase was `scalar` (28.04 to 35.29 ms, versus 35.63 ms for Zend). That
case still uses the ordinary single-field test.

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| int | `is_int($row['value'])` | 28.38 | 28.45 | 33.47 | 0.848 | 0.850 |
| string | `is_string($row['value'])` | 26.52 | 27.14 | 35.07 | 0.756 | 0.774 |
| bool | `is_bool($row['value'])` | 28.11 | 27.50 | 33.94 | 0.828 | 0.810 |
| float | `is_float($row['value'])` | 31.04 | 32.94 | 34.28 | 0.905 | 0.961 |
| scalar | `is_scalar($row['value'])` | 28.04 | 35.29 | 35.63 | 0.787 | 0.990 |
| numeric | `is_numeric($row['value'])` | 40.19 | 34.12 | 46.29 | 0.868 | 0.737 |
| array | `is_array($row['value'])` | 29.74 | 29.26 | 32.95 | 0.903 | 0.888 |
| null | `is_null($row['value'])` | 25.32 | 27.93 | 32.59 | 0.777 | 0.857 |
| countable | `is_countable($row['value'])` | 46.06 | 46.80 | 54.56 | 0.844 | 0.858 |
| iterable | `is_iterable($row['value'])` | 43.54 | 47.52 | 55.18 | 0.789 | 0.861 |
| nested | `is_string($row['meta']['value'])` | 62.66 | 44.07 | 54.84 | 1.143 | 0.804 |
| deep | `is_array($row['meta']['value'])` | 65.34 | 50.88 | 59.89 | 1.091 | 0.849 |
| decimal | `is_numeric($row['meta']['value'])` | 64.97 | 51.55 | 70.37 | 0.923 | 0.733 |
| nestedInt | `is_int($row['meta']['value'])` | 65.69 | 52.31 | 61.18 | 1.074 | 0.855 |
| nestedNull | `is_null($row['meta']['value'])` | 62.84 | 43.20 | 54.97 | 1.143 | 0.786 |
| nestedScalar | `is_scalar($row['meta']['value'])` | 62.79 | 47.44 | 57.03 | 1.101 | 0.832 |
| optional | `is_string($row['extra']['value'] ?? null)` | 78.70 | 43.10 | 68.39 | 1.151 | 0.630 |
| items | `is_array($row['extra']['value'] ?? null)` | 80.17 | 45.24 | 68.07 | 1.178 | 0.665 |
| amount | `is_numeric($row['extra']['value'] ?? '')` | 87.97 | 55.66 | 86.00 | 1.023 | 0.647 |
| missing | `is_null($row['extra']['value'] ?? null)` | 57.96 | 40.41 | 67.49 | 0.859 | 0.599 |
| fallback | `is_int($row['value'] ?? 0)` | 56.74 | 33.18 | 50.44 | 1.125 | 0.658 |
| label | `is_string($row['value'] ?? '')` | 55.19 | 31.43 | 46.77 | 1.180 | 0.672 |
| enabled | `is_bool($row['value'] ?? false)` | 54.03 | 32.69 | 44.44 | 1.216 | 0.736 |
| set | `isset($row['value']) && is_string($row['value'])` | 43.80 | 46.94 | 42.16 | 1.039 | 1.114 |
| positive | `is_int($row['value']) && $row['value'] > 0` | 39.24 | 43.94 | 35.87 | 1.094 | 1.225 |
| nonempty | `is_string($row['value']) && $row['value'] !== ''` | 40.39 | 40.73 | 41.82 | 0.966 | 0.974 |
| list | `is_array($row['value']) && count($row['value']) > 0` | 47.89 | 48.45 | 39.12 | 1.224 | 1.239 |
| number | `is_int($row['value']) \|\| is_float($row['value'])` | 52.79 | 55.10 | 49.22 | 1.073 | 1.120 |
| key | `is_string($row['value']) \|\| is_int($row['value'])` | 50.11 | 48.64 | 47.55 | 1.054 | 1.023 |
| present | `!is_null($row['meta']['value'])` | 63.26 | 44.41 | 55.85 | 1.133 | 0.795 |
| vInt | `is_int($value)` | 16.35 | 1.61 | 12.45 | 1.313 | 0.130 |
| vStr | `is_string($value)` | 17.58 | 1.63 | 12.88 | 1.365 | 0.127 |
| vBool | `is_bool($value)` | 16.03 | 2.11 | 12.63 | 1.269 | 0.167 |
| vNum | `is_numeric($value)` | 22.91 | 8.51 | 29.23 | 0.784 | 0.291 |
| vSimple | `is_scalar($value)` | 13.72 | 1.59 | 15.20 | 0.903 | 0.104 |
| vArray | `is_array($value)` | 15.71 | 1.63 | 12.35 | 1.272 | 0.132 |
| vNull | `is_null($value)` | 17.64 | 1.61 | 12.52 | 1.409 | 0.128 |
| vList | `is_iterable($value)` | 17.35 | 17.20 | 31.59 | 0.549 | 0.544 |
| vCount | `is_countable($value)` | 17.68 | 18.08 | 31.77 | 0.556 | 0.569 |
| vKey | `is_string($value) \|\| is_int($value)` | 17.98 | 1.80 | 16.55 | 1.086 | 0.109 |
