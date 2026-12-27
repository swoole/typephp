# Building labels with array_map

Each batch contains 64 records. The `list` group uses contiguous integer
keys and the `keyed` group uses string keys. Both groups assemble names,
paths and identifiers with concatenation and string interpolation. Cases
include nested offsets, optional tags, integer fields, trimming and case
conversion. The checksum combines the number of results across all
batches with a CRC of the final serialized array, including keys and order.

The compiler can collect up to eight pieces from an arrow expression.
It reads the fields directly, checks their types and formats the result
in one allocation. A failed check discards the partial array before
calling the original callback. This keeps the original order of any
observable reads and conversions.

The [runtime test](../../tests/compiler/operator/map-labels.phpt) covers
binary strings, integer limits, mixed keys, object conversions, missing
fields, overloaded offsets and type errors. The [compiler test](../../phpunit/src/MapLabelTest.php)
also checks that dynamic offsets, updates, nonliteral defaults and
nullable return declarations keep the ordinary callback.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/map-labels/workload.php -O2 --job 1 --build-dir build/labels-before -o labels-before
php bin/tpc.php benchmark/map-labels/workload.php -O2 --job 1 --build-dir build/labels-after -o labels-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./labels-before ./labels-after --workload map-labels --rounds 15 --iterations 8192
```

Choose an available CPU or omit `taskset`. Each round processes 8,192
batches (524,288 output strings per case). The runner rotates all three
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
ldd ./labels-before ./labels-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 38 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.515 for
`keyedLower`. The geometric mean of the time ratios changed from 1.628 to 0.398.

All optimized medians were below both comparison medians. An initial
15-round run under heavy host load also passed, with 37 cases above
the threshold before optimization and a highest optimized ratio of
0.520. The table reports a second 15-round run of the same executables
after host CPU load dropped. Each run passed the checksum checks.
In the second run all 600 same-round comparisons were within 1.30 times
Zend. Across the 40 cases, the median absolute deviation divided by
the case median was typically 4.6% for optimized TypePHP and 5.0% for
Zend (median across cases).

A code generation comparison against the previous version found
byte-identical C++ for all 49 earlier benchmark workloads.

| Case | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listPrefix | `'user:' . $r['id']` | 89.80 | 21.44 | 52.56 | 1.709 | 0.408 |
| listSuffix | `$r['name'] . '.json'` | 71.04 | 16.16 | 37.39 | 1.900 | 0.432 |
| listAffixes | `'[' . $r['name'] . ']'` | 89.25 | 16.32 | 49.73 | 1.795 | 0.328 |
| listPair | `$r['first'] . $r['last']` | 86.13 | 21.10 | 42.78 | 2.014 | 0.493 |
| listFull | `$r['first'] . ' ' . $r['last']` | 103.78 | 24.21 | 55.58 | 1.867 | 0.435 |
| listPath | `$r['group'] . '/' . $r['id']` | 119.62 | 27.86 | 72.58 | 1.648 | 0.384 |
| listLabel | `$r['id'] . ': ' . $r['name']` | 116.03 | 28.37 | 70.14 | 1.654 | 0.405 |
| listBounds | `$r['meta']['x'] . '-' . $r['meta']['y']` | 145.75 | 31.11 | 93.87 | 1.553 | 0.331 |
| listAddress | `$r['first'] . '.' . $r['last'] . '@example.org'` | 110.47 | 21.06 | 67.97 | 1.625 | 0.310 |
| listRoute | `'/groups/' . $r['group'] . '/users/' . $r['id']` | 122.15 | 25.52 | 81.36 | 1.501 | 0.314 |
| listDisplay | `"{$r['last']}, {$r['first']}"` | 96.56 | 24.53 | 49.05 | 1.968 | 0.500 |
| listKey | `"user-{$r['id']}"` | 68.84 | 20.68 | 48.99 | 1.405 | 0.422 |
| listOptional | `($r['tag'] ?? 'none') . ':' . $r['id']` | 125.50 | 31.28 | 76.11 | 1.649 | 0.411 |
| listFallback | `$r['name'] . ' ' . ($r['tag'] ?? '')` | 105.68 | 26.53 | 58.38 | 1.810 | 0.454 |
| listTrim | `trim($r['name']) . '!'` | 85.40 | 17.92 | 50.29 | 1.698 | 0.356 |
| listClean | `$r['id'] . ':' . trim($r['name'])` | 140.27 | 28.88 | 83.99 | 1.670 | 0.344 |
| listLower | `strtolower($r['first']) . '.' . strtolower($r['last'])` | 124.55 | 48.58 | 96.43 | 1.292 | 0.504 |
| listUpper | `strtoupper($r['group']) . '-' . $r['id']` | 142.91 | 39.50 | 88.15 | 1.621 | 0.448 |
| listPretty | `ltrim($r['name']) . ' (' . $r['group'] . ')'` | 129.40 | 22.84 | 77.17 | 1.677 | 0.296 |
| listMixed | `$r['group'] . ':' . $r['id'] . ':' . ($r['tag'] ?? '-')` | 147.29 | 32.20 | 105.50 | 1.396 | 0.305 |
| keyedPrefix | `'user:' . $r['id']` | 86.29 | 23.18 | 54.73 | 1.577 | 0.424 |
| keyedSuffix | `$r['name'] . '.json'` | 71.08 | 18.12 | 39.43 | 1.803 | 0.460 |
| keyedAffixes | `'[' . $r['name'] . ']'` | 85.84 | 18.45 | 49.85 | 1.722 | 0.370 |
| keyedPair | `$r['first'] . $r['last']` | 85.31 | 23.14 | 45.28 | 1.884 | 0.511 |
| keyedFull | `$r['first'] . ' ' . $r['last']` | 99.45 | 27.09 | 58.47 | 1.701 | 0.463 |
| keyedPath | `$r['group'] . '/' . $r['id']` | 115.80 | 30.51 | 76.05 | 1.523 | 0.401 |
| keyedLabel | `$r['id'] . ': ' . $r['name']` | 117.78 | 31.16 | 71.69 | 1.643 | 0.435 |
| keyedBounds | `$r['meta']['x'] . '-' . $r['meta']['y']` | 148.31 | 35.13 | 99.13 | 1.496 | 0.354 |
| keyedAddress | `$r['first'] . '.' . $r['last'] . '@example.org'` | 108.93 | 24.27 | 70.75 | 1.540 | 0.343 |
| keyedRoute | `'/groups/' . $r['group'] . '/users/' . $r['id']` | 124.39 | 28.59 | 87.18 | 1.427 | 0.328 |
| keyedDisplay | `"{$r['last']}, {$r['first']}"` | 101.06 | 26.56 | 55.37 | 1.825 | 0.480 |
| keyedKey | `"user-{$r['id']}"` | 69.66 | 24.08 | 54.70 | 1.274 | 0.440 |
| keyedOptional | `($r['tag'] ?? 'none') . ':' . $r['id']` | 130.21 | 31.93 | 81.25 | 1.603 | 0.393 |
| keyedFallback | `$r['name'] . ' ' . ($r['tag'] ?? '')` | 114.59 | 28.70 | 60.25 | 1.902 | 0.476 |
| keyedTrim | `trim($r['name']) . '!'` | 90.02 | 20.21 | 52.00 | 1.731 | 0.389 |
| keyedClean | `$r['id'] . ':' . trim($r['name'])` | 146.07 | 31.99 | 87.82 | 1.663 | 0.364 |
| keyedLower | `strtolower($r['first']) . '.' . strtolower($r['last'])` | 132.08 | 50.68 | 98.42 | 1.342 | 0.515 |
| keyedUpper | `strtoupper($r['group']) . '-' . $r['id']` | 143.69 | 45.31 | 94.64 | 1.518 | 0.479 |
| keyedPretty | `ltrim($r['name']) . ' (' . $r['group'] . ')'` | 130.54 | 25.33 | 82.40 | 1.584 | 0.307 |
| keyedMixed | `$r['group'] . ':' . $r['id'] . ':' . ($r['tag'] ?? '-')` | 149.03 | 37.11 | 111.52 | 1.336 | 0.333 |
