# Substring counts and string comparisons in callbacks

This PHP 8.4+ workload covers 14 filters, 14 maps, six queries and six
reductions. Batches of 64 rows contain mixed case, repeated delimiters,
empty strings and optional fields. Queries scan the full batch or match
the final row. Filters and maps accumulate result counts and checksum
the final serialized array. Queries accumulate IDs, keys or boolean
results. Reductions count occurrences or matching rows and sum IDs.

The compiler checks both string operands before using PHPX's
`countSubstring` or Zend's binary comparison functions. Either operand
can come from the callback input. The second can also be a literal or a
captured string. Each operation produces a signed integer that can feed
a comparison, checked arithmetic or the output array. If a dynamic
needle is empty, the ordinary callback raises the `ValueError` from
`substr_count`. An unselected branch never checks the needle.

The [runtime test](../../tests/compiler/operator/string-metrics.phpt)
covers non-overlapping matches, binary data, iteration keys, short
circuits, overloaded offsets, type errors and warning order. It checks
comparison signs for portability. The workload checksums the full integer
results of the comparison maps on the same host. The
[compiler test](../../phpunit/src/StringMetricTest.php) also checks that
ranged substring counts and comparisons with unsupported operands keep
the ordinary callback.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/string-metrics/workload.php -O2 --job 1 --build-dir build/metriccb-before -o metriccb-before
php bin/tpc.php benchmark/string-metrics/workload.php -O2 --job 1 --build-dir build/metriccb-after -o metriccb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./metriccb-before ./metriccb-after --workload string-metrics --rounds 15 --iterations 15625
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
ldd ./metriccb-before ./metriccb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 21 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.647 for
`mapRecord`. The geometric mean of the time ratios changed from 1.262 to 0.287.

The maximum of the 600 same-round ratios was 0.734. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 20 cases above 1.30, with a maximum of 1.717. That count includes
`filterEqual` at 1.30035 before rounding. The table uses the 15-round
comparison against `fad5ae50`. All 67 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| filterMany | `substr_count($r['path'], '/') > 1` | 74.60 | 21.01 | 73.37 | 1.017 | 0.286 |
| filterNone | `substr_count($r['path'], 'old') === 0` | 84.02 | 27.65 | 79.09 | 1.062 | 0.350 |
| filterField | `substr_count($r['path'], $r['token']) > 0` | 125.46 | 26.80 | 79.63 | 1.576 | 0.337 |
| filterCapture | `substr_count($r['path'], $needle) !== 0` | 107.21 | 23.09 | 82.44 | 1.301 | 0.280 |
| filterDefault | `substr_count($r['note'] ?? '', '/') >= 1` | 105.52 | 20.39 | 80.11 | 1.317 | 0.255 |
| filterEqual | `strcmp($r['path'], 'post/0') === 0` | 89.25 | 14.64 | 66.99 | 1.332 | 0.219 |
| filterNot | `strcasecmp($r['path'], 'USER/ADMIN') !== 0` | 100.55 | 21.68 | 77.70 | 1.294 | 0.279 |
| filterLess | `strcmp($r['path'], 'post') < 0` | 103.23 | 20.85 | 76.41 | 1.351 | 0.273 |
| filterAfter | `0 < strcasecmp($r['path'], $label)` | 103.80 | 16.23 | 81.32 | 1.276 | 0.200 |
| filterSame | `strcasecmp($r['path'], $r['label']) === 0` | 108.76 | 18.05 | 75.17 | 1.447 | 0.240 |
| filterOrder | `strcmp($r['path'], $r['label']) >= 0` | 112.57 | 23.54 | 78.13 | 1.441 | 0.301 |
| filterBoth | `$r['active'] && substr_count($r['path'], '/') === 1` | 86.88 | 21.17 | 76.35 | 1.138 | 0.277 |
| filterCompare | `substr_count($r['path'], '/') > substr_count($r['path'], 'old')` | 107.74 | 42.35 | 100.20 | 1.075 | 0.423 |
| filterMixed | `strlen($r['path']) > substr_count($r['path'], '/')` | 97.85 | 28.93 | 84.17 | 1.163 | 0.344 |
| mapCount | `substr_count($r['path'], '/')` | 67.02 | 22.69 | 64.65 | 1.037 | 0.351 |
| mapWide | `substr_count($r['path'], 'old')` | 73.30 | 25.06 | 67.19 | 1.091 | 0.373 |
| mapField | `substr_count($r['path'], $r['token'])` | 112.11 | 26.81 | 68.21 | 1.644 | 0.393 |
| mapCapture | `substr_count($r['path'], $needle)` | 100.88 | 26.71 | 74.00 | 1.363 | 0.361 |
| mapOptional | `substr_count($r['note'] ?? '', '/')` | 98.05 | 22.86 | 69.90 | 1.403 | 0.327 |
| mapCmp | `strcmp($r['path'], 'post/0')` | 85.12 | 18.31 | 60.40 | 1.409 | 0.303 |
| mapCase | `strcasecmp($r['path'], $label)` | 90.80 | 16.48 | 69.02 | 1.316 | 0.239 |
| mapOrder | `strcmp($r['path'], $r['label'])` | 100.06 | 27.29 | 65.74 | 1.522 | 0.415 |
| mapCheck | `substr_count($r['path'], '/') === 2` | 68.82 | 22.43 | 66.93 | 1.028 | 0.335 |
| mapSame | `0 === strcasecmp($r['path'], $r['label'])` | 104.91 | 23.78 | 71.53 | 1.467 | 0.332 |
| mapAdd | `1 + substr_count($r['path'], '/')` | 69.01 | 22.19 | 68.23 | 1.011 | 0.325 |
| mapChosen | `strcmp($r['path'], 'post') < 0 ? $r['id'] : 0` | 100.44 | 24.77 | 73.23 | 1.371 | 0.338 |
| mapPair | `[substr_count($r['path'], '/'), substr_count($r['path'], 'old')]` | 141.33 | 74.84 | 131.54 | 1.074 | 0.569 |
| mapRecord | `['id' => $r['id'], 'depth' => substr_count($r['path'], '/') + 1]` | 150.54 | 74.57 | 115.22 | 1.307 | 0.647 |
| anyLate | `substr_count($r['path'], 'Last') > 0 && $k > 0` | 75.19 | 20.52 | 71.18 | 1.056 | 0.288 |
| anyMiss | `substr_count($r['path'], '/') > 2 \|\| $k > 64` | 73.64 | 16.91 | 77.24 | 0.953 | 0.219 |
| allLate | `strcasecmp($r['path'], 'END/LAST') !== 0 && $k < 64` | 90.06 | 12.02 | 72.16 | 1.248 | 0.167 |
| allFull | `strcmp($r['path'], 'zz') < 0 && $k < 64` | 95.28 | 12.83 | 73.55 | 1.295 | 0.174 |
| findLate | `strcmp($r['path'], 'end/Last') === 0 && $k >= 0` | 91.57 | 17.20 | 69.07 | 1.326 | 0.249 |
| keyMiss | `substr_count($r['note'] ?? '', 'missing') !== 0 \|\| $k > 64` | 99.90 | 19.59 | 82.05 | 1.218 | 0.239 |
| reduceCount | `$sum + substr_count($r['path'], '/')` | 74.85 | 14.54 | 73.04 | 1.025 | 0.199 |
| reduceField | `$sum + substr_count($r['path'], $r['token'])` | 117.74 | 20.45 | 76.38 | 1.541 | 0.268 |
| reduceCapture | `$sum + substr_count($r['path'], $needle)` | 107.34 | 16.24 | 83.08 | 1.292 | 0.196 |
| reduceMany | `$sum + (substr_count($r['path'], '/') > 1 ? $r['id'] : 0)` | 96.75 | 19.78 | 74.03 | 1.307 | 0.267 |
| reduceSame | `$sum + (strcasecmp($r['path'], $r['label']) === 0 ? 1 : 0)` | 110.35 | 13.29 | 80.47 | 1.371 | 0.165 |
| reduceOrder | `$sum + (strcmp($r['path'], $label) < 0 ? $r['id'] : 0)` | 130.71 | 17.99 | 85.96 | 1.521 | 0.209 |
