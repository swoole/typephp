# Array chunks, padding and paired columns in callbacks

This workload measures 16 callbacks that return arrays, 12 that map rows
to counts, and 12 filters and short-circuit queries. Each input has 64
rows with short lists, mixed keys, nested fields and missing values. It
includes left and right padding, preserved chunk keys, duplicate column
names and numeric strings. The checksum combines per-batch results with
a CRC of the final serialized array for filters and maps.

The [runtime test](../../tests/compiler/operator/array-shapes.phpt)
covers holes, nulls, missing fields, duplicate keys, conversion calls,
references, invalid chunk widths and unequal input lengths. It checks
that queries skip later invalid rows. The [compiler test](../../phpunit/src/ArrayShapeTest.php)
checks code generation and fallback for unsupported arguments.

## Implementation

The compiler checks each visited row before borrowing its array fields.
For a positive literal chunk width, a count is the input size divided by
the width and rounded up. A padded count is the larger of the original
size and the absolute target size. Both skip the intermediate array.

A full chunk projection preserves or renumbers keys according to the
literal flag. Padding leaves keys alone when the input is already long
enough, and renumbers numeric keys when adding elements. Only literal
fills are eligible.

For `array_combine`, the fast path checks both lengths, visits buckets
in insertion order and uses Zend's key normalization. Counts use a set
of the normalized keys, so `7` and `"7"` count once and `"07"` stays
distinct. Unsupported conversions, invalid arguments and reference
entries that need ordinary copy semantics return to the original callback.
No PHPX source changes are required for this optimization.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX
for both programs. Follow the serial build
and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/array-shapes/workload.php -O2 --job 1 --build-dir build/shape-before -o shape-before
php bin/tpc.php benchmark/array-shapes/workload.php -O2 --job 1 --build-dir build/shape-after -o shape-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./shape-before ./shape-after --workload array-shapes --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches of 64 items after 128 warm-up batches. Short-circuit queries
may inspect fewer than 1,000,000 items. The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Build checks

For the local run, the CLI reported `PHP_DEBUG=0` and `Debug Build => no`.
The matching PHP 8.5 package's `php-config8.5` records `-g -O2` for C and
C++. The `-g` option requests symbols. The installed SDK defines
`ZEND_DEBUG` as 0. Both benchmark executables resolved the same
`libphp.so` and `libphpx.so` with `ldd`.

The PHPX CMake build used Release. The original 61 compile commands and
seven incremental compile commands used `-O2 -DNDEBUG`.
Each TypePHP build emitted six `g++ -c`
commands with `-O2`, no debug flag and no overriding optimization level.
The PHP compiler driver only builds the executables. Timing takes place
inside each workload.

```sh
php -n -r 'var_dump(PHP_DEBUG, PHP_VERSION);'
php -n -i | grep 'Debug Build'
php-config --configure-options
ldd ./shape-before ./shape-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 31 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.767 for
`mapKeys`. The geometric mean of the time ratios changed from 1.444 to 0.290.

All 40 optimized medians were lower than both baseline and Zend.
The geometric means of time relative to Zend were 0.611 for the 16
array projections, 0.169 for the 12 size projections and 0.184 for
the 12 filters and short-circuit queries.

An initial five-round screen of 1,536 batches with the compiler
immediately before this change had 35 medians above 1.30 times Zend.
The highest was 2.188 for `mapLeft`. The table uses the common baseline.

Of 600 same-round comparisons, 17 exceeded 1.30. Twelve occurred in
round 3, three in round 9 and two in round 12. The highest was 4.122
for `mapCombine` in round 3. The maximum median of paired ratios was
0.755. All rounds are included in the table.

A separate check alternated the optimized executable and Zend for five
rounds of 15,625 batches on the same CPU. All checksums matched. The
maximum ratio of medians was 0.932 for `mapKeys`. Of 200 same-round
comparisons, 16 exceeded 1.30 in round 2 and 21 in round 3. The highest
was 4.267 for `mapKeys`. The two consecutive optimized runs took 9.36
and 10.25 seconds, compared with 2.40 to 2.55 seconds for the others.
The slowdown spanned unrelated cases. Its cause is undetermined.

A second check split each of five rounds into five runs of 3,125
batches per engine, alternating which engine ran first. Each run used
the same warm-up. Checksums matched at equal batch counts. Summing the
five elapsed times per engine and case in each round gave a maximum
ratio of medians of 0.794 for `mapKeys`. One of 200 comparisons exceeded
1.30, at 1.334 for `mapKeys` in round 5. Both additional checks are
separate from the primary 15 rounds.

| Case | Callback expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapChunk | `array_chunk($r['items'], 2)` | 258.54 | 123.13 | 195.98 | 1.319 | 0.628 |
| mapPage | `array_chunk($r['meta']['items'], 3)` | 241.95 | 119.21 | 196.49 | 1.231 | 0.607 |
| mapKeep | `array_chunk($r['fields'], 2, true)` | 301.34 | 153.95 | 238.27 | 1.265 | 0.646 |
| mapReset | `array_chunk($r['fields'], 3, false)` | 284.75 | 139.05 | 219.90 | 1.295 | 0.632 |
| mapOptional | `array_chunk($r['extra'] ?? [], 4)` | 196.80 | 74.56 | 143.78 | 1.369 | 0.519 |
| mapPad | `array_pad($r['items'], 4, 0)` | 140.81 | 49.62 | 94.60 | 1.489 | 0.525 |
| mapLeft | `array_pad($r['items'], -5, null)` | 172.51 | 59.50 | 105.61 | 1.634 | 0.563 |
| mapNested | `array_pad($r['meta']['items'], 3, -1)` | 164.51 | 41.53 | 96.25 | 1.709 | 0.431 |
| mapMissing | `array_pad($r['extra'] ?? [], 2, '')` | 169.02 | 45.90 | 100.25 | 1.686 | 0.458 |
| mapPadKeys | `array_pad($r['fields'], 6, false)` | 205.40 | 108.39 | 155.85 | 1.318 | 0.696 |
| mapColumns | `array_combine($columns, $r['values'])` | 236.20 | 103.22 | 158.32 | 1.492 | 0.652 |
| mapCombine | `array_combine($r['keys'], $r['values'])` | 233.80 | 114.03 | 154.97 | 1.509 | 0.736 |
| mapZip | `array_combine($r['meta']['keys'], $r['meta']['values'])` | 267.55 | 128.37 | 180.99 | 1.478 | 0.709 |
| mapFlip | `array_combine($r['items'], $r['items'])` | 219.02 | 99.00 | 138.97 | 1.576 | 0.712 |
| mapKeys | `array_combine($r['keys'], $r['fields'])` | 237.74 | 118.97 | 155.15 | 1.532 | 0.767 |
| mapExtra | `array_combine($r['extra'] ?? [], $r['extra'] ?? [])` | 214.62 | 79.27 | 126.53 | 1.696 | 0.626 |
| mapSizeChunk | `count(array_chunk($r['items'], 2))` | 240.29 | 16.26 | 193.29 | 1.243 | 0.084 |
| mapSizePage | `count(array_chunk($r['meta']['items'], 3))` | 244.93 | 22.08 | 198.77 | 1.232 | 0.111 |
| mapSizeKeep | `count(array_chunk($r['fields'], 2, true))` | 271.74 | 20.76 | 218.19 | 1.245 | 0.095 |
| mapSizeReset | `count(array_chunk($r['fields'], 3, false))` | 258.67 | 20.83 | 208.12 | 1.243 | 0.100 |
| mapSizeOptional | `count(array_chunk($r['extra'] ?? [], 4))` | 191.91 | 16.39 | 132.85 | 1.445 | 0.123 |
| mapSizePad | `count(array_pad($r['items'], 4, 0))` | 159.70 | 15.84 | 94.28 | 1.694 | 0.168 |
| mapSizeLeft | `count(array_pad($r['items'], -5, null))` | 168.88 | 16.81 | 103.85 | 1.626 | 0.162 |
| mapSizeNested | `count(array_pad($r['meta']['items'], 3, -1))` | 159.30 | 22.32 | 95.96 | 1.660 | 0.233 |
| mapSizeMissing | `count(array_pad($r['extra'] ?? [], 2, ''))` | 158.92 | 16.19 | 107.96 | 1.472 | 0.150 |
| mapSizePadKeys | `count(array_pad($r['fields'], 6, false))` | 204.03 | 21.54 | 152.85 | 1.335 | 0.141 |
| mapSizeColumns | `count(array_combine($columns, $r['values']))` | 219.62 | 85.12 | 143.85 | 1.527 | 0.592 |
| mapSizeCombine | `count(array_combine($r['keys'], $r['values']))` | 227.58 | 95.29 | 154.10 | 1.477 | 0.618 |
| filterChunk | `count(array_chunk($r['items'], 2)) > 1` | 249.14 | 16.51 | 209.15 | 1.191 | 0.079 |
| filterMissing | `count(array_chunk($r['extra'] ?? [], 4)) === 0` | 206.15 | 14.92 | 149.84 | 1.376 | 0.100 |
| filterPadded | `count(array_pad($r['items'], -5, null)) > 5` | 181.95 | 11.30 | 116.60 | 1.560 | 0.097 |
| filterCombine | `count(array_combine($r['keys'], $r['values'])) === 4` | 242.45 | 93.67 | 165.68 | 1.463 | 0.565 |
| filterDistinct | `count(array_combine($r['items'], $r['items'])) >= 3` | 232.48 | 89.07 | 151.43 | 1.535 | 0.588 |
| filterExtra | `count(array_combine($r['extra'] ?? [], $r['extra'] ?? [])) > 0` | 215.16 | 68.30 | 143.37 | 1.501 | 0.476 |
| anyLarge | `count(array_chunk($r['items'], 2)) > 3` | 252.03 | 10.27 | 197.32 | 1.277 | 0.052 |
| allShort | `count(array_chunk($r['meta']['items'], 3)) <= 2` | 257.47 | 14.12 | 197.26 | 1.305 | 0.072 |
| findLong | `count(array_pad($r['items'], 4, 0)) > 6` | 171.47 | 10.98 | 111.51 | 1.538 | 0.098 |
| keyLong | `count(array_combine($r['items'], $r['items'])) > 6` | 226.61 | 80.70 | 153.12 | 1.480 | 0.527 |
| anyEmpty | `count(array_combine($r['extra'] ?? [], $r['extra'] ?? [])) === 0` | 5.58 | 0.45 | 3.55 | 1.571 | 0.128 |
| allValid | `count(array_combine($r['meta']['keys'], $r['meta']['values'])) >= 3` | 298.79 | 101.24 | 199.81 | 1.495 | 0.507 |
