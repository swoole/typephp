# Updating existing grouped counters

Each case warms up for 500 batches and then measures one call over
batches of 64 records. The eight groups initially share a template with
two zero-valued fields. The first updates must separate the arrays.
Subsequent iterations reuse the groups. The five `local` cases read
`$key = $row['group']` in the inner loop. The step is 3. Timings include
record setup and a checksum over the JSON encoding of all groups.

For a discarded increment or decrement, the compiler owns the outer key
before obtaining the writable group. It uses the PHPX counter helper on
the literal inner key. For `+=` and `-=`, the computed key and RHS are
captured by value before the write. A variable outer key is still read
after the RHS. When both tables are exclusive and mutable and both
operands are integers, checked arithmetic can update an existing plain
bucket. Other cases keep the normal lookup and assignment paths.

The [runtime test](../../tests/compiler/operator/group-updates.phpt)
checks references, copy-on-write, overflow, missing-key diagnostics,
numeric string keys and overloaded reads. The [compiler test](../../phpunit/src/GroupUpdateTest.php)
checks the guards and exclusions for dynamic receivers, effectful keys
and consumed results.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/group-updates/workload.php -O2 --job 1 --build-dir build/updates-before -o updates-before
php bin/tpc.php benchmark/group-updates/workload.php -O2 --job 1 --build-dir build/updates-after -o updates-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./updates-before ./updates-after --workload group-updates --rounds 15 --iterations 31250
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
ldd ./updates-before ./updates-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 38 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.018 for
`digitStep`. The geometric mean of the time ratios changed from 2.023 to 0.913.

All 40 cases improved relative to the earlier TypePHP binary and 36 ran
faster than Zend. For instance, `slotAdd` dropped from 170.33 ms to
58.80 ms, compared with 59.72 ms for Zend.

The generated C++ matched 28 of the 29 preceding workloads. The updated
[group statistics](../group-stats/) workload was rebuilt with the new
compiler and measured for nine rounds of 12,500 batches. All 40 checksums
matched and the highest time ratio to Zend was 1.010 (`localCreate`).

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| groupPost | `$out[$row['group']]['count']++` | 101.26 | 61.24 | 71.35 | 1.419 | 0.858 |
| groupDec | `--$out[$row['group']]['count']` | 99.46 | 58.37 | 72.28 | 1.376 | 0.808 |
| groupAdd | `$out[$row['group']]['sum'] += 1` | 179.25 | 62.89 | 70.54 | 2.541 | 0.892 |
| groupStep | `$out[$row['group']]['sum'] -= $step` | 181.42 | 61.95 | 70.24 | 2.583 | 0.882 |
| groupSum | `$out[$row['group']]['sum'] += $row['qty']` | 194.97 | 71.64 | 82.84 | 2.353 | 0.865 |
| groupFallback | `$out[$row['group']]['sum'] += ($row['qty'] ?? 0)` | 197.45 | 81.46 | 94.66 | 2.086 | 0.860 |
| groupBoth | `$out[$row['group']]['count']++; $out[$row['group']]['sum'] += $row['qty']` | 300.02 | 112.99 | 141.48 | 2.121 | 0.799 |
| slotPost | `$out[$row['id']]['count']++` | 100.59 | 57.87 | 59.81 | 1.682 | 0.968 |
| slotDec | `--$out[$row['id']]['count']` | 89.51 | 60.35 | 59.57 | 1.502 | 1.013 |
| slotAdd | `$out[$row['id']]['sum'] += 1` | 170.33 | 58.80 | 59.72 | 2.852 | 0.984 |
| slotStep | `$out[$row['id']]['sum'] -= $step` | 178.42 | 54.34 | 61.39 | 2.906 | 0.885 |
| slotSum | `$out[$row['id']]['sum'] += $row['qty']` | 191.65 | 71.49 | 76.43 | 2.507 | 0.935 |
| slotFallback | `$out[$row['id']]['sum'] += ($row['qty'] ?? 0)` | 191.39 | 76.74 | 83.25 | 2.299 | 0.922 |
| slotBoth | `$out[$row['id']]['count']++; $out[$row['id']]['sum'] += $row['qty']` | 299.93 | 116.58 | 121.22 | 2.474 | 0.962 |
| digitPost | `$out[$row['digit']]['count']++` | 104.80 | 54.06 | 65.71 | 1.595 | 0.823 |
| digitDec | `--$out[$row['digit']]['count']` | 92.72 | 53.29 | 64.21 | 1.444 | 0.830 |
| digitAdd | `$out[$row['digit']]['sum'] += 1` | 176.55 | 62.71 | 64.57 | 2.734 | 0.971 |
| digitStep | `$out[$row['digit']]['sum'] -= $step` | 181.44 | 64.09 | 62.96 | 2.882 | 1.018 |
| digitSum | `$out[$row['digit']]['sum'] += $row['qty']` | 199.18 | 70.28 | 74.25 | 2.683 | 0.947 |
| digitFallback | `$out[$row['digit']]['sum'] += ($row['qty'] ?? 0)` | 198.36 | 78.29 | 85.00 | 2.334 | 0.921 |
| digitBoth | `$out[$row['digit']]['count']++; $out[$row['digit']]['sum'] += $row['qty']` | 301.79 | 116.43 | 129.23 | 2.335 | 0.901 |
| nestedPost | `$out[$row['meta']['group']]['count']++` | 134.79 | 82.04 | 89.28 | 1.510 | 0.919 |
| nestedDec | `--$out[$row['meta']['group']]['count']` | 128.06 | 79.92 | 89.31 | 1.434 | 0.895 |
| nestedAdd | `$out[$row['meta']['group']]['sum'] += 1` | 204.30 | 83.49 | 91.94 | 2.222 | 0.908 |
| nestedStep | `$out[$row['meta']['group']]['sum'] -= $step` | 211.95 | 85.49 | 90.53 | 2.341 | 0.944 |
| nestedSum | `$out[$row['meta']['group']]['sum'] += $row['qty']` | 229.57 | 99.35 | 109.44 | 2.098 | 0.908 |
| nestedFallback | `$out[$row['meta']['group']]['sum'] += ($row['qty'] ?? 0)` | 221.97 | 100.07 | 115.70 | 1.918 | 0.865 |
| nestedBoth | `$out[$row['meta']['group']]['count']++; $out[$row['meta']['group']]['sum'] += $row['qty']` | 343.30 | 180.05 | 183.08 | 1.875 | 0.983 |
| optionalPost | `$out[$row['tag'] ?? 'other']['count']++` | 109.90 | 73.92 | 85.21 | 1.290 | 0.868 |
| optionalDec | `--$out[$row['tag'] ?? 'other']['count']` | 101.16 | 71.14 | 83.29 | 1.215 | 0.854 |
| optionalAdd | `$out[$row['tag'] ?? 'other']['sum'] += 1` | 179.55 | 78.48 | 86.27 | 2.081 | 0.910 |
| optionalStep | `$out[$row['tag'] ?? 'other']['sum'] -= $step` | 183.44 | 78.62 | 86.48 | 2.121 | 0.909 |
| optionalSum | `$out[$row['tag'] ?? 'other']['sum'] += $row['qty']` | 204.54 | 88.02 | 95.88 | 2.133 | 0.918 |
| optionalFallback | `$out[$row['tag'] ?? 'other']['sum'] += ($row['qty'] ?? 0)` | 212.15 | 94.58 | 107.79 | 1.968 | 0.877 |
| optionalBoth | `$out[$row['tag'] ?? 'other']['count']++; $out[$row['tag'] ?? 'other']['sum'] += $row['qty']` | 293.67 | 145.33 | 165.86 | 1.771 | 0.876 |
| localPost | `$out[$key]['count']++` | 107.16 | 70.91 | 72.90 | 1.470 | 0.973 |
| localAdd | `$out[$key]['sum'] += 1` | 172.42 | 73.64 | 73.11 | 2.358 | 1.007 |
| localStep | `$out[$key]['sum'] -= $step` | 184.13 | 72.59 | 72.04 | 2.556 | 1.008 |
| localFallback | `$out[$key]['sum'] += ($row['qty'] ?? 0)` | 193.40 | 94.61 | 97.05 | 1.993 | 0.975 |
| localBoth | `$out[$key]['count']++; $out[$key]['sum'] += $row['qty']` | 272.57 | 122.59 | 128.01 | 2.129 | 0.958 |
