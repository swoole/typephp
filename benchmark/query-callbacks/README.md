# Array queries with short-circuiting callbacks

Requires PHP 8.4 or later. Each batch has 64 records. The four groups
use `array_find`, `array_find_key`, `array_any` and `array_all`. The
callbacks declare both the row and key parameters to meet TypePHP's
[argument-count rules](../../docs/en/COMPATIBILITY_POLICY.md).
The `Code` cases use string keys and the other cases use integer keys.
The `all` group negates each predicate so all four functions visit the
same prefix of the array.

The `First` cases stop at the first row. `Final` and `Missing` scan the
entire array. The remaining cases vary the match position, field path,
key and condition. Checksums accumulate the returned ID, key or boolean
result, using -1 for missing IDs and integer keys and comparing the string
key with the expected code.

The generated scan checks argument types as it visits each row. It
returns immediately on a decisive result and copies the selected row or
key before the caller can change the input. A guard miss invokes the
original callback. The [runtime test](../../tests/compiler/operator/query-callbacks.phpt)
covers empty input, sparse and string keys, copy on write, references,
overloaded offsets, short circuiting, missing keys and argument type
errors. The [compiler test](../../phpunit/src/QueryCallbackTest.php)
checks that computed thresholds, computed keys, side effects and incompatible
callback signatures stay on the ordinary path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/query-callbacks/workload.php -O2 --job 1 --build-dir build/queries-before -o queries-before
php bin/tpc.php benchmark/query-callbacks/workload.php -O2 --job 1 --build-dir build/queries-after -o queries-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./queries-before ./queries-after --workload query-callbacks --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (up to two million visited records per case). The runner rotates all three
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
ldd ./queries-before ./queries-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 11 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.274 for
`keyBoth`. The geometric mean of the time ratios changed from 1.202 to 0.123.

All 40 medians were lower than the baseline and Zend medians.
For `findNested`, the largest baseline ratio, the median fell from
176.84 to 27.45 ms compared with 122.68 ms for Zend. The timing inputs
use the direct scan. The runtime test exercises replay separately.

The affected suite passed 1,040 PHPUnit tests (4,626 assertions) and
48 PHPTs. The standalone O2 regression program matched `php -n`.

Of the previous 43 benchmark translation units, 41 were byte-identical.
The change to missing-key warnings in boolean expressions affected the
fallback code in [filter-callbacks](../filter-callbacks/README.md) and
[reduce-callbacks](../reduce-callbacks/README.md). Both were rebuilt
and compared with their previously optimized binaries and Zend for
nine rounds of 9,600 batches. All 80 checksums matched. The respective
highest ratios to Zend were 0.471 and 0.270. Of the 80 medians, 45
were higher than in those previous TypePHP binaries. The largest increase
was `typedDefault` from 4.35 to 5.35 ms (+23.0%) compared with 42.37 ms
for Zend. These additional checks are separate from the table below.

The table gives elapsed time per batch run of 31,250 queries. The rows
visited per query follow from the input and stop condition. The timer
does not instrument the callback.

| Case | Visits | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | ---: | --- | ---: | ---: | ---: | ---: | ---: |
| findFirst | 1 | `$r['id'] === 0` | 7.61 | 1.55 | 6.35 | 1.200 | 0.244 |
| findEarly | 4 | `$r['active']` | 16.35 | 2.79 | 11.41 | 1.433 | 0.244 |
| findFinal | 64 | `$r['id'] === 63` | 150.52 | 12.91 | 121.91 | 1.235 | 0.106 |
| findMissing | 64 | `$r['status'] === 'missing'` | 131.82 | 14.04 | 122.74 | 1.074 | 0.114 |
| findNested | 61 | `$r['info']['rank'] >= 60` | 176.84 | 27.45 | 122.68 | 1.441 | 0.224 |
| findLabel | 48 | `$r['status'] === 'paid'` | 108.59 | 10.59 | 98.23 | 1.106 | 0.108 |
| findExists | 49 | `isset($r['bonus'])` | 100.86 | 11.28 | 82.79 | 1.218 | 0.136 |
| findBoth | 46 | `$r['active'] && $r['id'] > 40` | 121.73 | 24.87 | 91.53 | 1.330 | 0.272 |
| findCode | 59 | `$k === 'item-58'` | 134.54 | 8.83 | 101.31 | 1.328 | 0.087 |
| findPair | 39 | `$k >= 32 && $r['active']` | 78.14 | 8.33 | 69.06 | 1.131 | 0.121 |
| keyFirst | 1 | `$r['id'] === 0` | 7.60 | 1.14 | 6.18 | 1.230 | 0.185 |
| keyEarly | 4 | `$r['active']` | 15.64 | 2.18 | 11.14 | 1.404 | 0.196 |
| keyFinal | 64 | `$r['id'] === 63` | 144.38 | 14.63 | 121.71 | 1.186 | 0.120 |
| keyMissing | 64 | `$r['status'] === 'missing'` | 128.14 | 15.35 | 122.51 | 1.046 | 0.125 |
| keyNested | 61 | `$r['info']['rank'] >= 60` | 173.98 | 25.60 | 122.73 | 1.418 | 0.209 |
| keyLabel | 48 | `$r['status'] === 'paid'` | 106.31 | 11.99 | 98.17 | 1.083 | 0.122 |
| keyExists | 49 | `isset($r['bonus'])` | 100.74 | 12.40 | 81.39 | 1.238 | 0.152 |
| keyBoth | 46 | `$r['active'] && $r['id'] > 40` | 124.62 | 24.13 | 88.20 | 1.413 | 0.274 |
| keyCode | 59 | `$k === 'item-58'` | 131.26 | 4.13 | 103.21 | 1.272 | 0.040 |
| keyPair | 39 | `$k >= 32 && $r['active']` | 75.57 | 8.63 | 65.68 | 1.151 | 0.131 |
| anyFirst | 1 | `$r['id'] === 0` | 6.80 | 0.35 | 5.91 | 1.150 | 0.060 |
| anyEarly | 4 | `$r['active']` | 14.52 | 1.30 | 11.87 | 1.223 | 0.110 |
| anyFinal | 64 | `$r['id'] === 63` | 142.06 | 13.53 | 122.24 | 1.162 | 0.111 |
| anyMissing | 64 | `$r['status'] === 'missing'` | 127.25 | 13.50 | 122.00 | 1.043 | 0.111 |
| anyNested | 61 | `$r['info']['rank'] >= 60` | 177.42 | 23.94 | 123.53 | 1.436 | 0.194 |
| anyLabel | 48 | `$r['status'] === 'paid'` | 103.26 | 10.91 | 96.19 | 1.073 | 0.113 |
| anyExists | 49 | `isset($r['bonus'])` | 98.83 | 9.15 | 82.33 | 1.200 | 0.111 |
| anyBoth | 46 | `$r['active'] && $r['id'] > 40` | 123.25 | 24.52 | 93.75 | 1.315 | 0.262 |
| anyCode | 59 | `$k === 'item-58'` | 130.56 | 4.06 | 102.71 | 1.271 | 0.040 |
| anyPair | 39 | `$k >= 32 && $r['active']` | 73.85 | 7.23 | 68.92 | 1.071 | 0.105 |
| allFirst | 1 | `!($r['id'] === 0)` | 6.97 | 0.33 | 6.16 | 1.130 | 0.053 |
| allEarly | 4 | `!($r['active'])` | 13.75 | 1.69 | 12.24 | 1.124 | 0.138 |
| allFinal | 64 | `!($r['id'] === 63)` | 136.43 | 12.41 | 122.91 | 1.110 | 0.101 |
| allMissing | 64 | `!($r['status'] === 'missing')` | 121.70 | 13.91 | 126.32 | 0.963 | 0.110 |
| allNested | 61 | `!($r['info']['rank'] >= 60)` | 171.53 | 21.39 | 125.73 | 1.364 | 0.170 |
| allLabel | 48 | `!($r['status'] === 'paid')` | 103.25 | 10.71 | 97.74 | 1.056 | 0.110 |
| allExists | 49 | `!(isset($r['bonus']))` | 99.38 | 8.90 | 86.19 | 1.153 | 0.103 |
| allBoth | 46 | `!($r['active'] && $r['id'] > 40)` | 130.56 | 17.98 | 96.03 | 1.360 | 0.187 |
| allCode | 59 | `!($k === 'item-58')` | 127.33 | 4.49 | 104.15 | 1.223 | 0.043 |
| allPair | 39 | `!($k >= 32 && $r['active'])` | 71.52 | 4.39 | 71.10 | 1.006 | 0.062 |
