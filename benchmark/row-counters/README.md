# Grouped counter updates

Each of the 40 cases visits batches of 64 rows and updates an array
initialized once per case. Eight labels and eight integer IDs select the
buckets. The first update exercises copy-on-write. The remaining updates
accumulate in the same array. Every case warms up for 500 batches, then
the timer covers the full call including the weighted checksum of all
buckets. In the four `local` cases, `$key = $row['group']` runs in the
inner loop. The native integer step is 3.

For a statement such as `$out[$row['group']]++`, the compiler captures
the key by value before updating the array. It can discard the old value
and use the same PHPX helper as a counter with a local key. The helper
normalizes numeric keys, separates shared tables and uses PHP arithmetic
for references, non-integer values and overflow. The same statement-only
optimization for `+=` and `-=` now accepts a row field with a literal
fallback. Computed keys retain their evaluation point before the right
operand. Expressions that consume the result keep their ordinary lowering.

The [runtime fixture](../../tests/compiler/operator/row-counters.phpt)
covers numeric strings, binary keys, reference sharing, overflow, missing
buckets and overloaded reads that change a key. The [compiler test](../../phpunit/src/RowCounterTest.php)
checks the operand snapshots and the fallback for dynamic receivers
and value-producing expressions.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-counters/workload.php -O2 --job 1 --build-dir build/counters-before -o counters-before
php bin/tpc.php benchmark/row-counters/workload.php -O2 --job 1 --build-dir build/counters-after -o counters-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./counters-before ./counters-after --workload row-counters --rounds 15 --iterations 31250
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
ldd ./counters-before ./counters-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 15 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.231 for
`fixedSum`. The geometric mean of the time ratios changed from 1.188 to 0.945.

The 15 cases previously over the threshold finished at or below 1.007
times Zend. For example, `$out[$row['group']]++` took 40.83 ms, down
from 70.91 ms. Zend took 49.84 ms. Sixteen cases increased relative
to the previous TypePHP executable. The largest increase was 10.7%
for `groupSum` (54.62 to 60.49 ms).

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| groupPost | `$out[$row['group']]++` | 70.91 | 40.83 | 49.84 | 1.423 | 0.819 |
| groupPre | `++$out[$row['group']]` | 62.07 | 40.87 | 48.97 | 1.268 | 0.835 |
| groupDec | `$out[$row['group']]--` | 76.96 | 41.39 | 50.66 | 1.519 | 0.817 |
| groupAdd | `$out[$row['group']] += 1` | 48.23 | 48.74 | 50.99 | 0.946 | 0.956 |
| groupStep | `$out[$row['group']] -= $step` | 46.80 | 49.57 | 50.89 | 0.920 | 0.974 |
| groupSum | `$out[$row['group']] += $row['qty']` | 54.62 | 60.49 | 61.62 | 0.887 | 0.982 |
| groupSub | `$out[$row['group']] -= $row['qty']` | 58.41 | 57.81 | 63.01 | 0.927 | 0.918 |
| slotPost | `$out[$row['id']]++` | 75.64 | 38.10 | 41.66 | 1.816 | 0.915 |
| slotPre | `++$out[$row['id']]` | 64.74 | 37.35 | 41.09 | 1.576 | 0.909 |
| slotDec | `$out[$row['id']]--` | 77.32 | 32.11 | 40.22 | 1.922 | 0.798 |
| slotAdd | `$out[$row['id']] += 1` | 44.64 | 44.11 | 41.87 | 1.066 | 1.053 |
| slotStep | `$out[$row['id']] -= $step` | 44.27 | 46.11 | 41.89 | 1.057 | 1.101 |
| slotSum | `$out[$row['id']] += $row['qty']` | 54.34 | 57.30 | 55.38 | 0.981 | 1.035 |
| slotSub | `$out[$row['id']] -= $row['qty']` | 54.80 | 58.17 | 57.12 | 0.959 | 1.018 |
| digitPost | `$out[$row['digit']]++` | 78.20 | 36.90 | 45.02 | 1.737 | 0.819 |
| digitPre | `++$out[$row['digit']]` | 68.89 | 36.43 | 45.80 | 1.504 | 0.795 |
| digitDec | `$out[$row['digit']]--` | 77.72 | 37.82 | 45.03 | 1.726 | 0.840 |
| digitAdd | `$out[$row['digit']] += 1` | 43.30 | 44.58 | 46.16 | 0.938 | 0.966 |
| digitStep | `$out[$row['digit']] -= $step` | 43.39 | 44.74 | 45.20 | 0.960 | 0.990 |
| digitSum | `$out[$row['digit']] += $row['qty']` | 53.01 | 56.80 | 58.43 | 0.907 | 0.972 |
| digitSub | `$out[$row['digit']] -= $row['qty']` | 53.91 | 58.66 | 56.71 | 0.951 | 1.034 |
| nestedPost | `$out[$row['meta']['group']]++` | 101.30 | 66.71 | 66.55 | 1.522 | 1.002 |
| nestedPre | `++$out[$row['meta']['group']]` | 91.63 | 64.74 | 67.35 | 1.361 | 0.961 |
| nestedDec | `$out[$row['meta']['group']]--` | 100.83 | 68.48 | 68.04 | 1.482 | 1.007 |
| nestedAdd | `$out[$row['meta']['group']] += 1` | 70.27 | 67.26 | 67.85 | 1.036 | 0.991 |
| nestedStep | `$out[$row['meta']['group']] -= $step` | 69.06 | 68.42 | 68.96 | 1.001 | 0.992 |
| nestedSum | `$out[$row['meta']['group']] += $row['qty']` | 80.88 | 83.70 | 80.55 | 1.004 | 1.039 |
| nestedSub | `$out[$row['meta']['group']] -= $row['qty']` | 84.45 | 83.53 | 80.98 | 1.043 | 1.031 |
| optionalPost | `$out[$row['tag'] ?? 'other']++` | 83.14 | 54.46 | 61.47 | 1.352 | 0.886 |
| optionalPre | `++$out[$row['tag'] ?? 'other']` | 73.97 | 52.39 | 61.38 | 1.205 | 0.854 |
| optionalDec | `$out[$row['tag'] ?? 'other']--` | 84.69 | 54.86 | 63.06 | 1.343 | 0.870 |
| optionalAdd | `$out[$row['tag'] ?? 'other'] += 1` | 136.35 | 61.64 | 62.13 | 2.195 | 0.992 |
| optionalStep | `$out[$row['tag'] ?? 'other'] -= $step` | 136.53 | 62.64 | 63.97 | 2.134 | 0.979 |
| optionalSum | `$out[$row['tag'] ?? 'other'] += $row['qty']` | 70.24 | 72.72 | 73.23 | 0.959 | 0.993 |
| optionalSub | `$out[$row['tag'] ?? 'other'] -= $row['qty']` | 72.56 | 70.85 | 73.27 | 0.990 | 0.967 |
| localPost | `$out[$key]++` | 47.52 | 45.81 | 52.85 | 0.899 | 0.867 |
| localAdd | `$out[$key] += 1` | 45.83 | 46.41 | 54.77 | 0.837 | 0.847 |
| localStep | `$out[$key] -= $step` | 46.63 | 48.61 | 53.69 | 0.868 | 0.905 |
| localSum | `$out[$key] += $row['qty']` | 67.44 | 67.80 | 65.68 | 1.027 | 1.032 |
| fixedSum | `$out['total'] += $row['qty']` | 48.41 | 53.06 | 43.10 | 1.123 | 1.231 |
