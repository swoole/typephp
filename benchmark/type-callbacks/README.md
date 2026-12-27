# Type predicates in array callbacks

This workload requires PHP 8.4 or later. It compares 16 filters, 14 maps
and 10 queries. Each batch has 64 rows or 64 mixed values. Row tests
include nested fields, optional tags, numeric strings and combinations
of type checks with comparisons or conditional results. Query cases
either scan the entire input or stop at index 61. The checksum includes
the query results or the total output count plus a CRC of the last
serialized array.

The compiler reuses the type tests for direct field reads. It checks
the key or value in place, including the original input for a mixed
parameter. When a type guard fails, the original callback still runs.
A missing array key requires an ordinary read for its diagnostic unless
a coalescing expression supplies a default. The generated fallback uses
Zend's dimension reader for literal offsets, retaining each intermediate
value across calls to PHP.

The [runtime test](../../tests/compiler/operator/type-callbacks.phpt)
covers references, mixed keys, overloaded offsets, early returns, missing
keys, null parents, default values and parameter type errors. The
[compiler test](../../phpunit/src/TypeCallbackTest.php) checks that
dynamic keys, variable defaults and updates stay on the ordinary path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/type-callbacks/workload.php -O2 --job 1 --build-dir build/typecb-before -o typecb-before
php bin/tpc.php benchmark/type-callbacks/workload.php -O2 --job 1 --build-dir build/typecb-after -o typecb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./typecb-before ./typecb-after --workload type-callbacks --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches (1,000,000 input entries per case). The runner rotates all three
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
ldd ./typecb-before ./typecb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 14 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.590 for
`mapFlags`. The geometric mean of the time ratios changed from 1.146 to 0.203.

The table uses the first 15 rounds. A second 15 rounds with the same
binaries produced a highest optimized ratio of 0.594 for `mapFlags` and
a geometric mean of 0.200. In that run 16 baseline medians exceeded 1.30.
Both runs matched all checksums. The limit applies to medians. Three of
600 individual comparisons exceeded 1.30 in each run. The first set was
in round 14 (`mapValue`, `mapAmount`, `mapFlags`, maximum 3.366) and the
second in round 3 (`filterText`, `filterList`, `filterScalar`, maximum 1.674).

Generated C++ for the previous 52 benchmark workloads was byte-identical
to the versions before this change. The ten query callbacks leave their
key parameter unused, which produces ten compiler warnings in the fallback
closures.

| Case | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| filterInt | `is_int($r['v'])` | 87.20 | 18.89 | 62.06 | 1.405 | 0.304 |
| filterText | `is_string($r['v'])` | 86.95 | 20.10 | 72.01 | 1.207 | 0.279 |
| filterList | `is_array($r['v'])` | 81.48 | 17.61 | 63.31 | 1.287 | 0.278 |
| filterNull | `is_null($r['v'])` | 67.98 | 15.70 | 58.92 | 1.154 | 0.266 |
| filterScalar | `is_scalar($r['v'])` | 95.26 | 23.09 | 74.57 | 1.278 | 0.310 |
| filterNumeric | `is_numeric($r['v'])` | 98.29 | 25.02 | 76.18 | 1.290 | 0.328 |
| filterOptional | `is_string($r['tag'] ?? null)` | 100.98 | 11.62 | 73.36 | 1.377 | 0.158 |
| filterDeep | `is_bool($r['info']['x'])` | 111.33 | 20.18 | 79.90 | 1.393 | 0.253 |
| filterNumber | `is_int($r['v']) \|\| is_float($r['v'])` | 110.85 | 26.96 | 78.56 | 1.411 | 0.343 |
| filterPositive | `is_int($r['v']) && $r['v'] > 0` | 92.39 | 17.00 | 66.79 | 1.383 | 0.255 |
| mapInt | `is_int($r['v'])` | 75.19 | 19.84 | 56.18 | 1.338 | 0.353 |
| mapFloat | `is_float($r['v'])` | 81.48 | 20.35 | 61.39 | 1.327 | 0.331 |
| mapBool | `is_bool($r['v'])` | 77.96 | 19.74 | 59.03 | 1.321 | 0.334 |
| mapScalar | `is_scalar($r['v'])` | 84.74 | 18.29 | 65.91 | 1.286 | 0.277 |
| mapNumeric | `is_numeric($r['v'])` | 103.01 | 24.80 | 68.63 | 1.501 | 0.361 |
| mapDeep | `is_array($r['info']['x'])` | 113.82 | 25.94 | 78.81 | 1.444 | 0.329 |
| mapOptional | `is_numeric($r['tag'] ?? '')` | 101.05 | 22.95 | 77.36 | 1.306 | 0.297 |
| mapValue | `is_string($r['v']) ? trim($r['v']) : ''` | 131.69 | 30.23 | 70.69 | 1.863 | 0.428 |
| mapAmount | `is_int($r['v']) ? $r['v'] * 2 : 0` | 108.13 | 25.02 | 63.66 | 1.699 | 0.393 |
| mapFlags | `['id' => $r['id'], 'set' => !is_null($r['v'])]` | 152.55 | 70.29 | 119.15 | 1.280 | 0.590 |
| anyLate | `is_string($r['late'])` | 73.48 | 6.65 | 59.32 | 1.239 | 0.112 |
| anyMiss | `is_array($r['late'])` | 72.28 | 6.96 | 58.60 | 1.234 | 0.119 |
| allFull | `is_scalar($r['late'])` | 73.83 | 5.67 | 60.70 | 1.216 | 0.093 |
| allLate | `is_int($r['late'])` | 70.27 | 7.95 | 58.05 | 1.211 | 0.137 |
| findLate | `!is_int($r['late'])` | 71.89 | 7.85 | 62.31 | 1.154 | 0.126 |
| findMiss | `is_null($r['late'])` | 66.50 | 7.85 | 61.98 | 1.073 | 0.127 |
| keyLate | `is_string($r['late'])` | 73.61 | 9.43 | 57.49 | 1.280 | 0.164 |
| keyMiss | `is_float($r['late'])` | 79.69 | 8.53 | 58.10 | 1.372 | 0.147 |
| filterValueInt | `is_int($v)` | 45.88 | 5.40 | 51.93 | 0.883 | 0.104 |
| filterValueText | `is_string($v)` | 47.80 | 6.96 | 53.26 | 0.898 | 0.131 |
| filterValueNumeric | `is_numeric($v)` | 54.40 | 13.08 | 64.77 | 0.840 | 0.202 |
| filterValueScalar | `is_scalar($v)` | 49.51 | 9.11 | 60.65 | 0.816 | 0.150 |
| filterValueNull | `!is_null($v)` | 54.64 | 10.56 | 58.29 | 0.937 | 0.181 |
| filterValueNumber | `is_int($v) \|\| is_float($v)` | 49.26 | 7.31 | 59.85 | 0.823 | 0.122 |
| mapValueString | `is_string($v)` | 37.74 | 10.57 | 47.58 | 0.793 | 0.222 |
| mapValueNumeric | `is_numeric($v)` | 42.45 | 14.49 | 58.96 | 0.720 | 0.246 |
| mapValueArray | `is_array($v)` | 35.86 | 8.81 | 48.56 | 0.738 | 0.181 |
| mapValueLength | `is_string($v) ? strlen($v) : 0` | 39.19 | 10.61 | 51.40 | 0.762 | 0.207 |
| anyValueMiss | `is_object($v)` | 42.03 | 2.24 | 51.79 | 0.811 | 0.043 |
| allValuePass | `!is_object($v)` | 43.91 | 2.52 | 54.18 | 0.810 | 0.046 |
