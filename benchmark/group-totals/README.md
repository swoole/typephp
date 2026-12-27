# Building grouped totals from empty arrays

Each of the 40 cases starts every batch with an empty array and processes
64 records. The data contains eight group names, integer IDs, their decimal
strings, nested keys, optional fields and integer quantities. The step is
3. The five `local` cases read `$key = $row['group']` in the inner loop.
Each case warms up for 500 batches. Timing includes record setup, a bucket
count per batch and a weighted checksum of the last batch's totals.

For assignments such as `$out[$row['key']] = ($out[$row['key']] ?? 0) + $row['qty']`,
the compiler first owns the computed key. It probes the two RHS terms
without invoking PHP code. Integers use checked addition or subtraction.
Overflow, non-integers and overloaded reads take the ordinary expression
path. Both paths copy the result before resolving the write. A local
variable key is still captured after the RHS. A discarded `??=` with a
mixed key and native integer default probes the table first. A hit needs
neither a key temporary nor a writable lookup. A miss uses the ordinary
assignment path.

The [runtime fixture](../../tests/compiler/operator/group-totals.phpt)
covers numeric and binary keys, null and missing fields, warnings, COW,
references, overflow and overloaded reads. The [compiler test](../../phpunit/src/GroupedTotalTest.php)
checks operand order and exclusions for dynamic input and calls.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/group-totals/workload.php -O2 --job 1 --build-dir build/totals-before -o totals-before
php bin/tpc.php benchmark/group-totals/workload.php -O2 --job 1 --build-dir build/totals-after -o totals-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./totals-before ./totals-after --workload group-totals --rounds 15 --iterations 31250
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
ldd ./totals-before ./totals-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 23 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.084 for
`slotRev`. The geometric mean of the time ratios changed from 1.371 to 0.903.

Thirty-three cases ran faster than Zend. For example, initializing a
bucket with `$out[$row['id']] ??= 0` before incrementing it took 89.58 ms,
down from 177.42 ms. Zend took 92.55 ms. Only `localCount` increased
relative to the previous TypePHP binary (89.52 to 90.10 ms).

## Regression checks

The generated C++ matched the preceding compiler for 25 of 27 earlier
workloads. The two exceptions now report a missing array key on a direct
field read next to a coalesced operand. Each was rebuilt at O2 and timed
over nine rounds of 12,500 batches. All checksums matched. The highest
time ratios to Zend were 1.162 for the 48 [row choices](../row-choices/)
and 1.150 for the 40 [row lookups](../row-lookups/).

## Per-case medians

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| groupCount | `$out[$row['group']] = ($out[$row['group']] ?? 0) + 1` | 89.93 | 77.21 | 91.17 | 0.987 | 0.847 |
| groupStep | `$out[$row['group']] = ($out[$row['group']] ?? 0) - $step` | 115.70 | 77.65 | 92.39 | 1.252 | 0.840 |
| groupRev | `$out[$row['group']] = 1 + ($out[$row['group']] ?? 0)` | 115.94 | 79.97 | 92.67 | 1.251 | 0.863 |
| groupSum | `$out[$row['group']] = ($out[$row['group']] ?? 0) + $row['qty']` | 156.35 | 87.76 | 105.69 | 1.479 | 0.830 |
| groupSub | `$out[$row['group']] = ($out[$row['group']] ?? 0) - $row['qty']` | 158.02 | 90.80 | 103.05 | 1.533 | 0.881 |
| groupInit | `$out[$row['group']] ??= 0; $out[$row['group']]++` | 167.03 | 86.52 | 101.38 | 1.648 | 0.853 |
| groupDefault | `$out[$row['group']] ??= 0; $out[$row['group']] += $row['qty']` | 140.99 | 106.42 | 121.76 | 1.158 | 0.874 |
| slotCount | `$out[$row['id']] = ($out[$row['id']] ?? 0) + 1` | 96.44 | 91.58 | 86.60 | 1.114 | 1.057 |
| slotStep | `$out[$row['id']] = ($out[$row['id']] ?? 0) - $step` | 129.01 | 93.57 | 86.88 | 1.485 | 1.077 |
| slotRev | `$out[$row['id']] = 1 + ($out[$row['id']] ?? 0)` | 126.52 | 95.43 | 88.05 | 1.437 | 1.084 |
| slotSum | `$out[$row['id']] = ($out[$row['id']] ?? 0) + $row['qty']` | 167.89 | 106.48 | 99.41 | 1.689 | 1.071 |
| slotSub | `$out[$row['id']] = ($out[$row['id']] ?? 0) - $row['qty']` | 165.58 | 102.66 | 99.56 | 1.663 | 1.031 |
| slotInit | `$out[$row['id']] ??= 0; $out[$row['id']]++` | 177.42 | 89.58 | 92.55 | 1.917 | 0.968 |
| slotDefault | `$out[$row['id']] ??= 0; $out[$row['id']] += $row['qty']` | 154.41 | 116.81 | 110.18 | 1.401 | 1.060 |
| digitCount | `$out[$row['digit']] = ($out[$row['digit']] ?? 0) + 1` | 97.31 | 93.02 | 95.70 | 1.017 | 0.972 |
| digitStep | `$out[$row['digit']] = ($out[$row['digit']] ?? 0) - $step` | 123.30 | 94.36 | 98.60 | 1.251 | 0.957 |
| digitRev | `$out[$row['digit']] = 1 + ($out[$row['digit']] ?? 0)` | 121.02 | 94.46 | 98.61 | 1.227 | 0.958 |
| digitSum | `$out[$row['digit']] = ($out[$row['digit']] ?? 0) + $row['qty']` | 156.89 | 105.06 | 108.24 | 1.449 | 0.971 |
| digitSub | `$out[$row['digit']] = ($out[$row['digit']] ?? 0) - $row['qty']` | 160.17 | 101.73 | 110.28 | 1.452 | 0.922 |
| digitInit | `$out[$row['digit']] ??= 0; $out[$row['digit']]++` | 192.19 | 96.27 | 106.72 | 1.801 | 0.902 |
| digitDefault | `$out[$row['digit']] ??= 0; $out[$row['digit']] += $row['qty']` | 160.86 | 119.56 | 125.08 | 1.286 | 0.956 |
| nestedCount | `$out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) + 1` | 182.38 | 108.21 | 133.29 | 1.368 | 0.812 |
| nestedStep | `$out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) - $step` | 188.38 | 106.91 | 132.25 | 1.424 | 0.808 |
| nestedRev | `$out[$row['meta']['group']] = 1 + ($out[$row['meta']['group']] ?? 0)` | 185.20 | 107.95 | 136.34 | 1.358 | 0.792 |
| nestedSum | `$out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) + $row['qty']` | 221.61 | 127.04 | 149.31 | 1.484 | 0.851 |
| nestedSub | `$out[$row['meta']['group']] = ($out[$row['meta']['group']] ?? 0) - $row['qty']` | 221.95 | 128.54 | 152.10 | 1.459 | 0.845 |
| nestedInit | `$out[$row['meta']['group']] ??= 0; $out[$row['meta']['group']]++` | 220.00 | 129.66 | 141.13 | 1.559 | 0.919 |
| nestedDefault | `$out[$row['meta']['group']] ??= 0; $out[$row['meta']['group']] += $row['qty']` | 193.88 | 147.02 | 165.45 | 1.172 | 0.889 |
| optionalCount | `$out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) + 1` | 147.83 | 87.85 | 115.21 | 1.283 | 0.763 |
| optionalStep | `$out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) - $step` | 150.24 | 90.95 | 115.23 | 1.304 | 0.789 |
| optionalRev | `$out[$row['tag'] ?? 'other'] = 1 + ($out[$row['tag'] ?? 'other'] ?? 0)` | 148.31 | 87.62 | 114.15 | 1.299 | 0.768 |
| optionalSum | `$out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) + $row['qty']` | 185.48 | 102.54 | 128.87 | 1.439 | 0.796 |
| optionalSub | `$out[$row['tag'] ?? 'other'] = ($out[$row['tag'] ?? 'other'] ?? 0) - $row['qty']` | 190.27 | 100.30 | 126.69 | 1.502 | 0.792 |
| optionalInit | `$out[$row['tag'] ?? 'other'] ??= 0; $out[$row['tag'] ?? 'other']++` | 168.72 | 99.78 | 130.76 | 1.290 | 0.763 |
| optionalDefault | `$out[$row['tag'] ?? 'other'] ??= 0; $out[$row['tag'] ?? 'other'] += $row['qty']` | 167.00 | 125.45 | 150.13 | 1.112 | 0.836 |
| localCount | `$out[$key] = ($out[$key] ?? 0) + 1` | 89.52 | 90.10 | 88.60 | 1.010 | 1.017 |
| localStep | `$out[$key] = ($out[$key] ?? 0) - $step` | 153.58 | 81.29 | 85.70 | 1.792 | 0.949 |
| localSum | `$out[$key] = ($out[$key] ?? 0) + $row['qty']` | 179.77 | 96.38 | 97.06 | 1.852 | 0.993 |
| localInit | `$out[$key] ??= 0; $out[$key]++` | 99.74 | 81.36 | 82.00 | 1.216 | 0.992 |
| localDefault | `$out[$key] ??= 0; $out[$key] += $row['qty']` | 121.81 | 100.14 | 104.42 | 1.167 | 0.959 |
