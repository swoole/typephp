# Nested grouped statistics

Each case warms up for 500 batches. Each timed batch starts with an
empty array and visits 64 records. The records contain eight group names,
integer IDs, their decimal strings, nested keys, optional fields and an
integer quantity. The five `local` cases assign `$key = $row['group']`
in the inner loop. The checksum includes the group count for each batch
and the CRC32 of the JSON representation of the final nested array.
Timing also includes record setup and checksum calculation.

A read such as `$out[$row['key']]['sum'] ?? 0` first probes the outer
table. A missing or null group selects the default. A plain array allows
a second probe for the literal field. Unsupported offsets and overloaded
groups take the original expression path. Integers use checked arithmetic.
A discarded `??=` can skip a writable lookup on a hit. For a missing field
with an integer default the compiler uses the normal captured write,
without retaining a copy of the outer array across the update.

Computed keys and RHS values are owned at their original evaluation
points. A local variable used as the outer key is still read after the
RHS. Compound updates check the resolved group's type before using the
integer counter helper.

The [runtime fixture](../../tests/compiler/operator/group-stats.phpt)
checks COW, references to groups and fields, overflow, nulls, key
normalization and the order of overloaded offset operations. The
[compiler test](../../phpunit/src/GroupStatsTest.php) checks the generated
snapshots and fallback paths for dynamic keys and consumed results.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/group-stats/workload.php -O2 --job 1 --build-dir build/stats-before -o stats-before
php bin/tpc.php benchmark/group-stats/workload.php -O2 --job 1 --build-dir build/stats-after -o stats-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./stats-before ./stats-after --workload group-stats --rounds 15 --iterations 31250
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
ldd ./stats-before ./stats-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 38 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.167 for
`slotInit`. The geometric mean of the time ratios changed from 2.186 to 0.888.

All 40 cases improved relative to the earlier TypePHP executable and 31
ran faster than Zend. For example, `slotDefault` initializes the sum with
`??= 0` and adds the quantity to it. Its median fell from 653.07 ms to
163.14 ms, compared with 156.70 ms on Zend. The generated C++ for all
28 previous benchmark workloads was unchanged from the preceding round.

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| groupCount | `$out[$row['group']]['sum'] = ($out[$row['group']]['sum'] ?? 0) + 1` | 245.08 | 103.60 | 144.33 | 1.698 | 0.718 |
| groupSum | `$out[$row['group']]['sum'] = ($out[$row['group']]['sum'] ?? 0) + $row['qty']` | 295.11 | 114.96 | 156.08 | 1.891 | 0.737 |
| groupSub | `$out[$row['group']]['sum'] = ($out[$row['group']]['sum'] ?? 0) - $row['qty']` | 295.54 | 118.48 | 152.25 | 1.941 | 0.778 |
| groupIndex | `$out[$row['group']][0] = ($out[$row['group']][0] ?? 0) + $row['qty']` | 283.02 | 109.60 | 141.62 | 1.998 | 0.774 |
| groupInit | `$out[$row['group']]['sum'] ??= 0; $out[$row['group']]['sum']++` | 533.18 | 155.64 | 157.95 | 3.376 | 0.985 |
| groupDefault | `$out[$row['group']]['sum'] ??= 0; $out[$row['group']]['sum'] += $row['qty']` | 649.83 | 143.17 | 170.28 | 3.816 | 0.841 |
| groupCreate | `$out[$row['group']] ??= ['sum' => 0]; $out[$row['group']]['sum'] += $row['qty']` | 299.00 | 146.74 | 149.27 | 2.003 | 0.983 |
| slotCount | `$out[$row['id']]['sum'] = ($out[$row['id']]['sum'] ?? 0) + 1` | 253.69 | 121.66 | 137.67 | 1.843 | 0.884 |
| slotSum | `$out[$row['id']]['sum'] = ($out[$row['id']]['sum'] ?? 0) + $row['qty']` | 295.44 | 131.42 | 143.53 | 2.058 | 0.916 |
| slotSub | `$out[$row['id']]['sum'] = ($out[$row['id']]['sum'] ?? 0) - $row['qty']` | 294.99 | 131.98 | 143.77 | 2.052 | 0.918 |
| slotIndex | `$out[$row['id']][0] = ($out[$row['id']][0] ?? 0) + $row['qty']` | 282.78 | 124.89 | 134.01 | 2.110 | 0.932 |
| slotInit | `$out[$row['id']]['sum'] ??= 0; $out[$row['id']]['sum']++` | 548.58 | 170.82 | 146.35 | 3.748 | 1.167 |
| slotDefault | `$out[$row['id']]['sum'] ??= 0; $out[$row['id']]['sum'] += $row['qty']` | 653.07 | 163.14 | 156.70 | 4.168 | 1.041 |
| slotCreate | `$out[$row['id']] ??= ['sum' => 0]; $out[$row['id']]['sum'] += $row['qty']` | 305.88 | 159.70 | 138.15 | 2.214 | 1.156 |
| digitCount | `$out[$row['digit']]['sum'] = ($out[$row['digit']]['sum'] ?? 0) + 1` | 251.73 | 118.88 | 148.82 | 1.691 | 0.799 |
| digitSum | `$out[$row['digit']]['sum'] = ($out[$row['digit']]['sum'] ?? 0) + $row['qty']` | 294.30 | 134.10 | 157.43 | 1.869 | 0.852 |
| digitSub | `$out[$row['digit']]['sum'] = ($out[$row['digit']]['sum'] ?? 0) - $row['qty']` | 298.34 | 133.63 | 158.02 | 1.888 | 0.846 |
| digitIndex | `$out[$row['digit']][0] = ($out[$row['digit']][0] ?? 0) + $row['qty']` | 287.87 | 125.69 | 142.15 | 2.025 | 0.884 |
| digitInit | `$out[$row['digit']]['sum'] ??= 0; $out[$row['digit']]['sum']++` | 549.50 | 167.56 | 160.62 | 3.421 | 1.043 |
| digitDefault | `$out[$row['digit']]['sum'] ??= 0; $out[$row['digit']]['sum'] += $row['qty']` | 654.14 | 157.42 | 168.38 | 3.885 | 0.935 |
| digitCreate | `$out[$row['digit']] ??= ['sum' => 0]; $out[$row['digit']]['sum'] += $row['qty']` | 322.02 | 158.32 | 146.70 | 2.195 | 1.079 |
| nestedCount | `$out[$row['meta']['group']]['sum'] = ($out[$row['meta']['group']]['sum'] ?? 0) + 1` | 299.84 | 145.47 | 180.76 | 1.659 | 0.805 |
| nestedSum | `$out[$row['meta']['group']]['sum'] = ($out[$row['meta']['group']]['sum'] ?? 0) + $row['qty']` | 342.50 | 160.62 | 196.68 | 1.741 | 0.817 |
| nestedSub | `$out[$row['meta']['group']]['sum'] = ($out[$row['meta']['group']]['sum'] ?? 0) - $row['qty']` | 345.11 | 165.12 | 198.47 | 1.739 | 0.832 |
| nestedIndex | `$out[$row['meta']['group']][0] = ($out[$row['meta']['group']][0] ?? 0) + $row['qty']` | 337.49 | 148.60 | 186.90 | 1.806 | 0.795 |
| nestedInit | `$out[$row['meta']['group']]['sum'] ??= 0; $out[$row['meta']['group']]['sum']++` | 590.26 | 206.23 | 203.68 | 2.898 | 1.013 |
| nestedDefault | `$out[$row['meta']['group']]['sum'] ??= 0; $out[$row['meta']['group']]['sum'] += $row['qty']` | 714.95 | 195.64 | 212.04 | 3.372 | 0.923 |
| nestedCreate | `$out[$row['meta']['group']] ??= ['sum' => 0]; $out[$row['meta']['group']]['sum'] += $row['qty']` | 353.80 | 192.16 | 191.88 | 1.844 | 1.001 |
| optionalCount | `$out[$row['tag'] ?? 'other']['sum'] = ($out[$row['tag'] ?? 'other']['sum'] ?? 0) + 1` | 254.70 | 116.45 | 160.27 | 1.589 | 0.727 |
| optionalSum | `$out[$row['tag'] ?? 'other']['sum'] = ($out[$row['tag'] ?? 'other']['sum'] ?? 0) + $row['qty']` | 294.17 | 133.74 | 175.62 | 1.675 | 0.762 |
| optionalSub | `$out[$row['tag'] ?? 'other']['sum'] = ($out[$row['tag'] ?? 'other']['sum'] ?? 0) - $row['qty']` | 298.32 | 134.18 | 177.69 | 1.679 | 0.755 |
| optionalIndex | `$out[$row['tag'] ?? 'other'][0] = ($out[$row['tag'] ?? 'other'][0] ?? 0) + $row['qty']` | 293.08 | 124.92 | 166.17 | 1.764 | 0.752 |
| optionalInit | `$out[$row['tag'] ?? 'other']['sum'] ??= 0; $out[$row['tag'] ?? 'other']['sum']++` | 544.26 | 165.62 | 182.31 | 2.985 | 0.908 |
| optionalDefault | `$out[$row['tag'] ?? 'other']['sum'] ??= 0; $out[$row['tag'] ?? 'other']['sum'] += $row['qty']` | 646.05 | 166.33 | 194.86 | 3.315 | 0.854 |
| optionalCreate | `$out[$row['tag'] ?? 'other'] ??= ['sum' => 0]; $out[$row['tag'] ?? 'other']['sum'] += $row['qty']` | 299.83 | 166.10 | 172.73 | 1.736 | 0.962 |
| localCount | `$out[$key]['sum'] = ($out[$key]['sum'] ?? 0) + 1` | 110.67 | 102.21 | 131.02 | 0.845 | 0.780 |
| localSum | `$out[$key]['sum'] = ($out[$key]['sum'] ?? 0) + $row['qty']` | 169.39 | 117.77 | 145.94 | 1.161 | 0.807 |
| localInit | `$out[$key]['sum'] ??= 0; $out[$key]['sum']++` | 495.86 | 148.18 | 141.69 | 3.500 | 1.046 |
| localDefault | `$out[$key]['sum'] ??= 0; $out[$key]['sum'] += $row['qty']` | 627.76 | 150.49 | 158.13 | 3.970 | 0.952 |
| localCreate | `$out[$key] ??= ['sum' => 0]; $out[$key]['sum'] += $row['qty']` | 264.76 | 145.80 | 134.23 | 1.972 | 1.086 |
