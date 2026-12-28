# Comparing keyed records with array_diff_assoc and array_intersect_assoc

These 40 loops compare the values at matching keys in two arrays. They
model comparing changed settings against saved options, checking access
flags, applying shared defaults to nested preferences, comparing optional
fields with `?? []` and checking lists of integer IDs by position.
Each batch uses 64 rows. After a warm-up of 128 batches, each case times
either building a result, reindexing with `array_values`, counting, testing
a key with `isset` or reading a value with a default. The checksums cover
the accumulated scalar results or batch sizes and the last serialized
projection.

[ValueFilterOptimizer](../../src/Optimizer/ValueFilterOptimizer.php)
uses the second array as a lookup table. It scans the first array in
order and probes by the original string or integer key. Two integers
can be compared directly, and two strings must be byte-equal. For mixed
scalar types, nulls, booleans and floats, Zend's `string_compare_function`
compares the PHP string representations. For example, `2` matches `"2"`
and differs from `"02"`. A null value in a bucket differs from a missing
key.

Both operations rebuild their output, including the cursor and the next
index for appending. A fused `array_values` projection appends directly.
Counting and reading literal keys avoid building an output array. The
scan continues after finding a requested key because a later comparison
can trigger a conversion or throw. When a guard fails, the compiler
discards any partial result and calls PHP with the original inputs.

The [runtime test](../../tests/compiler/operator/assoc-filters.phpt)
checks references, snapshots, append indices, cursor positions, numeric
strings, binary strings, nulls and late conversions. The
[compiler test](../../phpunit/src/ValueFilterTest.php) checks the emitted
loops and rejects additional arguments and computed sources.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/assoc-filters/workload.php -O2 --job 1 --build-dir build/afilter-before -o afilter-before
php bin/tpc.php benchmark/assoc-filters/workload.php -O2 --job 1 --build-dir build/afilter-after -o afilter-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./afilter-before ./afilter-after --workload assoc-filters --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches (1,000,000 input rows per case). The runner rotates all three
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
ldd ./afilter-before ./afilter-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 24 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.864 for
`copy_diff_nested`. The geometric mean of the time ratios changed from 1.321 to 0.525.

There were 35 individual ratios above 1.30 among the 600 same-round
comparisons. Round 7 accounted for 15 of these and had the largest
ratio, 6.080 for `copy_diff_flags`. For that case the optimized median
was 142.03 ms and the round 7 time was about 1,050 ms. Across the 40
cases the largest median of paired ratios was 0.846. No samples were
removed. The cause of the variation was not isolated.

Five separate rounds alternated just the optimized binary and Zend on
the same core, using the same inputs and 15,625 batches. All checksums
matched. The largest ratio of medians was 0.900 for `copy_diff_nested`.
Two of 200 individual ratios exceeded 1.30. The peak for `copy_diff_flags`
was 2.821 in round 1 (ratio of medians 0.882) and for `has_diff_optional`
it was 1.578 in round 5 (ratio of medians 0.357). These rounds are
separate from the 15-round results in the table.

The initial screen using the compiler immediately before this change
found 18 of 40 medians above 1.30, with a maximum of 1.481 (five rounds
of 1,536 batches). Another seven rounds of 3,072 batches compared two
implementations. Direct integer and string equality reduced the median
in 34 of 40 cases relative to calling Zend's string comparator for every
scalar pair. The geometric mean of the ratios was 0.778, with a maximum
of 1.067 for `copy_diff_nested`.

All 84 previous benchmark programs generated byte-identical main C++
files compared with the preceding compiler.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copy_diff_prefs | `array_diff_assoc($r['new'], $r['old'])` | 259.68 | 161.95 | 228.53 | 1.136 | 0.709 |
| count_diff_prefs | `count(array_diff_assoc($r['new'], $r['old']))` | 239.08 | 107.74 | 217.57 | 1.099 | 0.495 |
| has_diff_prefs | `isset(array_diff_assoc($r['new'], $r['old'])['limit'])` | 257.16 | 102.37 | 228.20 | 1.127 | 0.449 |
| read_diff_prefs | `array_diff_assoc($r['new'], $r['old'])['limit'] ?? -1` | 340.58 | 127.61 | 238.75 | 1.426 | 0.534 |
| copy_diff_flags | `array_diff_assoc($r['perms'], $flags)` | 206.73 | 142.03 | 170.15 | 1.215 | 0.835 |
| count_diff_flags | `count(array_diff_assoc($r['perms'], $flags))` | 188.48 | 91.71 | 154.98 | 1.216 | 0.592 |
| has_diff_flags | `isset(array_diff_assoc($r['perms'], $flags)['write'])` | 207.93 | 102.77 | 174.60 | 1.191 | 0.589 |
| copy_values_diff_flags | `array_values(array_diff_assoc($r['perms'], $flags))` | 260.38 | 133.91 | 211.54 | 1.231 | 0.633 |
| copy_diff_nested | `array_diff_assoc($r['meta']['prefs'], $defaults)` | 231.37 | 166.02 | 192.13 | 1.204 | 0.864 |
| count_diff_nested | `count(array_diff_assoc($r['meta']['prefs'], $defaults))` | 213.76 | 103.53 | 187.46 | 1.140 | 0.552 |
| has_diff_nested | `isset(array_diff_assoc($r['meta']['prefs'], $defaults)['mode'])` | 257.77 | 117.99 | 199.83 | 1.290 | 0.590 |
| copy_values_diff_nested | `array_values(array_diff_assoc($r['meta']['prefs'], $defaults))` | 332.62 | 151.03 | 245.44 | 1.355 | 0.615 |
| copy_diff_optional | `array_diff_assoc($r['options'] ?? [], $r['previous'] ?? [])` | 234.27 | 99.51 | 166.60 | 1.406 | 0.597 |
| count_diff_optional | `count(array_diff_assoc($r['options'] ?? [], $r['previous'] ?? []))` | 210.31 | 61.20 | 151.42 | 1.389 | 0.404 |
| has_diff_optional | `isset(array_diff_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit'])` | 229.33 | 62.92 | 165.27 | 1.388 | 0.381 |
| read_diff_optional | `array_diff_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit'] ?? -1` | 257.92 | 86.23 | 163.68 | 1.576 | 0.527 |
| copy_diff_ids | `array_diff_assoc($r['ids'], $r['saved'])` | 280.54 | 114.51 | 200.61 | 1.398 | 0.571 |
| count_diff_ids | `count(array_diff_assoc($r['ids'], $r['saved']))` | 266.55 | 64.77 | 185.38 | 1.438 | 0.349 |
| has_diff_ids | `isset(array_diff_assoc($r['ids'], $r['saved'])[1])` | 261.07 | 66.31 | 212.41 | 1.229 | 0.312 |
| read_values_diff_ids | `array_values(array_diff_assoc($r['ids'], $r['saved']))[0] ?? -1` | 341.04 | 88.73 | 253.03 | 1.348 | 0.351 |
| copy_intersect_prefs | `array_intersect_assoc($r['new'], $r['old'])` | 279.90 | 132.38 | 222.07 | 1.260 | 0.596 |
| count_intersect_prefs | `count(array_intersect_assoc($r['new'], $r['old']))` | 273.64 | 92.40 | 209.29 | 1.307 | 0.442 |
| has_intersect_prefs | `isset(array_intersect_assoc($r['new'], $r['old'])['limit'])` | 310.59 | 105.32 | 223.33 | 1.391 | 0.472 |
| read_intersect_prefs | `array_intersect_assoc($r['new'], $r['old'])['limit'] ?? -1` | 336.53 | 123.42 | 226.35 | 1.487 | 0.545 |
| copy_intersect_flags | `array_intersect_assoc($r['perms'], $flags)` | 213.58 | 141.18 | 186.13 | 1.147 | 0.759 |
| count_intersect_flags | `count(array_intersect_assoc($r['perms'], $flags))` | 210.64 | 95.60 | 165.26 | 1.275 | 0.579 |
| has_intersect_flags | `isset(array_intersect_assoc($r['perms'], $flags)['write'])` | 223.97 | 104.57 | 183.68 | 1.219 | 0.569 |
| copy_values_intersect_flags | `array_values(array_intersect_assoc($r['perms'], $flags))` | 257.02 | 140.73 | 220.61 | 1.165 | 0.638 |
| copy_intersect_nested | `array_intersect_assoc($r['meta']['prefs'], $defaults)` | 270.89 | 154.43 | 200.56 | 1.351 | 0.770 |
| count_intersect_nested | `count(array_intersect_assoc($r['meta']['prefs'], $defaults))` | 248.93 | 105.12 | 179.23 | 1.389 | 0.587 |
| has_intersect_nested | `isset(array_intersect_assoc($r['meta']['prefs'], $defaults)['mode'])` | 262.59 | 112.26 | 194.60 | 1.349 | 0.577 |
| copy_values_intersect_nested | `array_values(array_intersect_assoc($r['meta']['prefs'], $defaults))` | 340.86 | 149.24 | 226.40 | 1.506 | 0.659 |
| copy_intersect_optional | `array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? [])` | 239.86 | 97.57 | 164.26 | 1.460 | 0.594 |
| count_intersect_optional | `count(array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? []))` | 235.12 | 59.34 | 151.00 | 1.557 | 0.393 |
| has_intersect_optional | `isset(array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit'])` | 231.19 | 64.13 | 162.87 | 1.419 | 0.394 |
| read_intersect_optional | `array_intersect_assoc($r['options'] ?? [], $r['previous'] ?? [])['limit'] ?? -1` | 272.28 | 85.21 | 166.86 | 1.632 | 0.511 |
| copy_intersect_ids | `array_intersect_assoc($r['ids'], $r['saved'])` | 264.58 | 119.13 | 201.81 | 1.311 | 0.590 |
| count_intersect_ids | `count(array_intersect_assoc($r['ids'], $r['saved']))` | 250.51 | 67.65 | 191.25 | 1.310 | 0.354 |
| has_intersect_ids | `isset(array_intersect_assoc($r['ids'], $r['saved'])[1])` | 265.94 | 67.14 | 203.17 | 1.309 | 0.330 |
| read_values_intersect_ids | `array_values(array_intersect_assoc($r['ids'], $r['saved']))[0] ?? -1` | 352.16 | 90.15 | 243.69 | 1.445 | 0.370 |
