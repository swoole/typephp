# String searches in callbacks

This PHP 8.4+ workload covers 14 filters, 12 maps, eight queries and six
reductions. Batches of 64 rows include mixed case, empty strings, missing
notes, nulls and matches at different offsets. Queries match the last row
or scan the full batch. Filters and maps accumulate output counts and
checksum the final serialized array. Queries accumulate IDs, keys or
boolean results. Reductions count matches or sum IDs.

A strict comparison against `false` can check for absence without computing
a position or building the matching suffix. Only a forward search with
no offset can use a prefix test for a strict comparison against zero.
The callback can read a literal, a captured string, a second field or a
string iteration key as its needle. It checks both operands before testing
the bytes, including when the needle is empty. A failed check returns
control to the ordinary callback.

The [runtime test](../../tests/compiler/operator/search-callbacks.phpt)
checks empty needles, embedded zero bytes, mixed case, short circuits,
overloaded offsets, key types, exceptions and diagnostic order. The
[search compiler test](../../phpunit/src/SearchCallbackTest.php) checks
the generated search operations and ordinary callbacks for loose equality,
reverse searches compared to zero and calls with a third argument.
The [string compiler test](../../phpunit/src/StringCallbackTest.php)
also checks the guard on a needle read from an iteration key.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/search-callbacks/workload.php -O2 --job 1 --build-dir build/searchcb-before -o searchcb-before
php bin/tpc.php benchmark/search-callbacks/workload.php -O2 --job 1 --build-dir build/searchcb-after -o searchcb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./searchcb-before ./searchcb-after --workload search-callbacks --rounds 15 --iterations 15625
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
ldd ./searchcb-before ./searchcb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 10 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.608 for
`mapRecord`. The geometric mean of the time ratios changed from 1.107 to 0.236.

The maximum of the 600 same-round ratios was 0.634. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 10 cases above 1.30, with a maximum of 1.627. The table uses the
15-round comparison against `fad5ae50`. All 66 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| filterHas | `strpos($r['path'], 'new') !== false` | 69.78 | 15.00 | 68.11 | 1.024 | 0.220 |
| filterMiss | `strpos($r['path'], '/') === false` | 73.02 | 14.94 | 71.82 | 1.017 | 0.208 |
| filterStart | `strpos($r['path'], 'user') === 0` | 69.45 | 14.10 | 74.35 | 0.934 | 0.190 |
| filterSkip | `strpos($r['path'], 'post') !== 0` | 74.50 | 19.64 | 76.23 | 0.977 | 0.258 |
| filterIHas | `stripos($r['path'], 'new') !== false` | 78.67 | 20.47 | 79.03 | 0.996 | 0.259 |
| filterIStart | `stripos($r['path'], 'user') === 0` | 75.66 | 17.06 | 82.70 | 0.915 | 0.206 |
| filterLast | `strrpos($r['path'], '/') !== false` | 77.08 | 18.65 | 77.14 | 0.999 | 0.242 |
| filterStr | `strstr($r['path'], 'old') !== false` | 76.88 | 18.41 | 78.45 | 0.980 | 0.235 |
| filterDefault | `strpos($r['note'] ?? '', 'user') === 0` | 109.75 | 11.26 | 76.20 | 1.440 | 0.148 |
| filterField | `strpos($r['path'], $r['token']) !== false` | 123.84 | 21.95 | 80.39 | 1.541 | 0.273 |
| filterPrefix | `stripos($r['path'], $r['prefix']) === 0` | 127.18 | 21.42 | 88.26 | 1.441 | 0.243 |
| filterCapture | `stripos($r['path'], $needle) !== false` | 121.75 | 22.27 | 84.96 | 1.433 | 0.262 |
| filterBoth | `$r['active'] && strpos($r['path'], '/') !== false` | 88.44 | 19.27 | 77.04 | 1.148 | 0.250 |
| filterEither | `strpos($r['path'], 'new') !== false \|\| stripos($r['path'], 'admin') !== false` | 97.18 | 30.64 | 102.75 | 0.946 | 0.298 |
| mapFound | `false !== strpos($r['path'], 'old')` | 71.82 | 22.33 | 69.00 | 1.041 | 0.324 |
| mapMiss | `stripos($r['path'], 'user') === false` | 74.93 | 22.49 | 74.34 | 1.008 | 0.303 |
| mapStart | `0 === strpos($r['path'], 'user')` | 64.58 | 15.88 | 67.01 | 0.964 | 0.237 |
| mapNotStart | `stripos($r['path'], 'post') !== 0` | 68.20 | 19.61 | 74.88 | 0.911 | 0.262 |
| mapLast | `strrpos($r['path'], '/') === false` | 66.44 | 16.87 | 63.75 | 1.042 | 0.265 |
| mapStr | `strstr($r['path'], 'old') === false` | 70.42 | 21.04 | 73.20 | 0.962 | 0.287 |
| mapField | `stripos($r['path'], $r['token']) !== false` | 126.45 | 28.34 | 81.48 | 1.552 | 0.348 |
| mapContains | `str_contains($r['path'], $r['token'])` | 111.26 | 23.84 | 70.60 | 1.576 | 0.338 |
| mapCapture | `strpos($r['path'], $needle) !== false` | 105.40 | 20.46 | 70.39 | 1.497 | 0.291 |
| mapChosen | `strpos($r['path'], 'post') === 0 ? $r['id'] : 0` | 75.76 | 21.27 | 71.50 | 1.060 | 0.297 |
| mapPair | `[strpos($r['path'], '/') !== false, stripos($r['path'], 'user') === 0]` | 128.19 | 60.80 | 140.67 | 0.911 | 0.432 |
| mapRecord | `['id' => $r['id'], 'new' => stripos($r['path'], 'new') !== false]` | 143.64 | 74.79 | 122.99 | 1.168 | 0.608 |
| anyLate | `strpos($r['path'], 'end/') === 0 && $k > 0` | 72.20 | 11.12 | 79.04 | 0.914 | 0.141 |
| anyMiss | `stripos($r['path'], 'missing') !== false \|\| $k > 64` | 81.05 | 15.62 | 81.03 | 1.000 | 0.193 |
| allLate | `stripos($r['path'], 'last') === false && $k < 64` | 78.21 | 23.10 | 80.80 | 0.968 | 0.286 |
| allFull | `strpos($r['path'], 'bad') !== 0 && $k < 64` | 70.94 | 10.09 | 74.00 | 0.959 | 0.136 |
| findLate | `strstr($r['path'], 'Last') !== false && $k >= 0` | 73.75 | 18.40 | 72.01 | 1.024 | 0.255 |
| findMiss | `strrpos($r['path'], 'bad') !== false \|\| $k > 64` | 73.24 | 18.78 | 71.63 | 1.022 | 0.262 |
| keyLate | `stripos($r['path'], 'END') === 0 && $k > 0` | 68.66 | 12.66 | 82.78 | 0.829 | 0.153 |
| keyMiss | `strpos($r['note'] ?? '', 'missing') !== false \|\| $k > 64` | 115.67 | 14.30 | 82.59 | 1.401 | 0.173 |
| reduceHas | `$sum + (strpos($r['path'], '/') !== false ? 1 : 0)` | 72.62 | 11.78 | 72.82 | 0.997 | 0.162 |
| reduceStart | `$sum + (stripos($r['path'], 'user') === 0 ? $r['id'] : 0)` | 101.97 | 14.45 | 87.44 | 1.166 | 0.165 |
| reduceMiss | `$sum + (strrpos($r['path'], '/') === false ? 1 : 0)` | 73.05 | 10.85 | 75.48 | 0.968 | 0.144 |
| reduceField | `$sum + (strpos($r['path'], $r['token']) !== false ? 1 : 0)` | 134.73 | 16.33 | 85.44 | 1.577 | 0.191 |
| reduceCapture | `$sum + (stripos($r['path'], $needle) !== false ? $r['id'] : 0)` | 156.64 | 20.38 | 96.98 | 1.615 | 0.210 |
| reduceStr | `$sum + (strstr($r['path'], 'old') !== false ? $r['id'] : 0)` | 107.66 | 15.53 | 86.52 | 1.244 | 0.179 |
