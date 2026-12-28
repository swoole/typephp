# String replacement in callbacks

This PHP 8.4+ workload covers 16 maps, 12 filters, six queries and six
reductions. Batches of 64 rows include paths with repeated separators,
empty strings, optional fields, and search and replacement strings that
vary by row. Queries match the last row or scan the whole batch. Filters
and maps accumulate output counts and checksum the final serialized array.
Queries accumulate IDs, keys or boolean results. Reductions sum byte
lengths or matching IDs.

The compiler checks the three arguments of `str_replace` in order. It can
read literals, captured strings, callback inputs and optional fields.
A map that needs the string can write the replacement result directly to
the output slot. If only the byte length is used, the compiler calls
`typephp_replace_length`, which counts non-overlapping replacements
without allocating the output string. Array arguments, coercions and a
fourth argument for the replacement count use the ordinary callback.

The [runtime test](../../tests/compiler/operator/replace-callbacks.phpt)
covers embedded zero bytes, empty and overlapping search patterns,
replacement growth and deletion, array subjects, key preservation,
overloaded offsets, short circuits, type errors and diagnostic order.
The [compiler test](../../phpunit/src/ReplaceCallbackTest.php)
checks direct result writes, byte length calculations and fallbacks
for array arguments, expressions and a count parameter.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/replace-callbacks/workload.php -O2 --job 1 --build-dir build/replacecb-before -o replacecb-before
php bin/tpc.php benchmark/replace-callbacks/workload.php -O2 --job 1 --build-dir build/replacecb-after -o replacecb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./replacecb-before ./replacecb-after --workload replace-callbacks --rounds 15 --iterations 15625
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
ldd ./replacecb-before ./replacecb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 22 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.713 for
`mapPair`. The geometric mean of the time ratios changed from 1.343 to 0.302.

The maximum of the 600 same-round ratios was 0.938. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 21 cases above 1.30, with a maximum of 1.750. The table uses the
15-round comparison against `fad5ae50`. All 68 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapPath | `str_replace('/', '-', $r['path'])` | 109.06 | 53.44 | 104.55 | 1.043 | 0.511 |
| mapClean | `str_replace('/', '', $r['path'])` | 120.00 | 65.13 | 101.07 | 1.187 | 0.644 |
| mapGrow | `str_replace('/', '%2F', $r['path'])` | 107.03 | 54.87 | 104.35 | 1.026 | 0.526 |
| mapWide | `str_replace('user/', 'u/', $r['path'])` | 111.18 | 55.65 | 94.84 | 1.172 | 0.587 |
| mapWords | `str_replace('old', 'new', $r['path'])` | 101.59 | 49.37 | 88.45 | 1.149 | 0.558 |
| mapDefault | `str_replace('/', '.', $r['note'] ?? '')` | 142.81 | 53.25 | 99.99 | 1.428 | 0.533 |
| mapField | `str_replace($r['token'], '', $r['path'])` | 175.85 | 68.83 | 111.09 | 1.583 | 0.620 |
| mapValue | `str_replace('/', $r['label'], $r['path'])` | 178.53 | 64.25 | 116.27 | 1.535 | 0.553 |
| mapBoth | `str_replace($r['token'], $r['label'], $r['path'])` | 194.62 | 68.12 | 119.29 | 1.632 | 0.571 |
| mapCapture | `str_replace($needle, $label, $r['path'])` | 162.09 | 49.38 | 107.65 | 1.506 | 0.459 |
| mapRemoveSize | `strlen(str_replace('/', '', $r['path']))` | 146.66 | 29.23 | 105.57 | 1.389 | 0.277 |
| mapGrowSize | `strlen(str_replace('/', '%2F', $r['path']))` | 129.61 | 30.66 | 104.94 | 1.235 | 0.292 |
| mapFieldSize | `strlen(str_replace($r['token'], $r['label'], $r['path']))` | 204.06 | 40.45 | 119.02 | 1.715 | 0.340 |
| mapCheck | `strlen(str_replace('old', '', $r['path'])) > 5` | 139.62 | 27.25 | 96.28 | 1.450 | 0.283 |
| mapPair | `[str_replace('/', '-', $r['path']), str_replace('/', '', $r['path'])]` | 255.16 | 145.81 | 204.54 | 1.247 | 0.713 |
| mapRecord | `['id' => $r['id'], 'slug' => str_replace('/', '-', $r['path'])]` | 200.11 | 110.85 | 160.29 | 1.248 | 0.692 |
| filterClean | `strlen(str_replace('/', '', $r['path'])) > 4` | 153.19 | 31.92 | 117.31 | 1.306 | 0.272 |
| filterShort | `strlen(str_replace('user/', '', $r['path'])) <= 5` | 133.89 | 28.57 | 105.13 | 1.274 | 0.272 |
| filterGrow | `strlen(str_replace('/', '%2F', $r['path'])) >= 10` | 138.07 | 29.98 | 118.64 | 1.164 | 0.253 |
| filterZero | `strlen(str_replace('other', '', $r['path'])) === 0` | 137.60 | 24.95 | 97.16 | 1.416 | 0.257 |
| filterDefault | `strlen(str_replace('/', '', $r['note'] ?? '')) !== 0` | 165.66 | 26.95 | 111.29 | 1.489 | 0.242 |
| filterField | `strlen(str_replace($r['token'], '', $r['path'])) >= 4` | 197.42 | 37.33 | 120.16 | 1.643 | 0.311 |
| filterValue | `strlen(str_replace('/', $r['label'], $r['path'])) > 6` | 202.96 | 32.32 | 136.35 | 1.488 | 0.237 |
| filterBoth | `strlen(str_replace($r['token'], $r['label'], $r['path'])) < 6` | 214.47 | 38.50 | 129.91 | 1.651 | 0.296 |
| filterCapture | `strlen(str_replace($needle, '', $r['path'])) === 5` | 171.38 | 23.36 | 113.47 | 1.510 | 0.206 |
| filterCompare | `strlen(str_replace('/', '', $r['path'])) < strlen($r['path'])` | 173.66 | 36.16 | 127.93 | 1.357 | 0.283 |
| filterActive | `$r['active'] && strlen(str_replace('/', '', $r['path'])) > 3` | 139.92 | 29.68 | 111.39 | 1.256 | 0.266 |
| filterWords | `6 < strlen(str_replace('old', 'legacy', $r['path']))` | 137.43 | 28.55 | 110.21 | 1.247 | 0.259 |
| anyLate | `strlen(str_replace('/', '', $r['path'])) > 9 && $k > 0` | 149.42 | 22.68 | 118.09 | 1.265 | 0.192 |
| anyMiss | `strlen(str_replace('/', '%2F', $r['path'])) > 20 \|\| $k > 64` | 137.02 | 24.17 | 122.49 | 1.119 | 0.197 |
| allLate | `strlen(str_replace('/', '-', $r['path'])) < 12 && $k < 64` | 133.79 | 14.32 | 124.85 | 1.072 | 0.115 |
| allFull | `strlen(str_replace($r['token'], '', $r['path'])) <= 12 && $k < 64` | 190.82 | 30.49 | 129.98 | 1.468 | 0.235 |
| findLate | `strlen(str_replace('/', '', $r['path'])) === 11 && $k >= 0` | 149.15 | 24.62 | 118.53 | 1.258 | 0.208 |
| keyMiss | `strlen(str_replace('old', '', $r['note'] ?? '')) > 12 \|\| $k > 64` | 157.90 | 21.48 | 107.91 | 1.463 | 0.199 |
| reduceClean | `$sum + strlen(str_replace('/', '', $r['path']))` | 144.49 | 21.17 | 115.59 | 1.250 | 0.183 |
| reduceGrow | `$sum + strlen(str_replace('/', '%2F', $r['path']))` | 134.60 | 20.79 | 121.86 | 1.105 | 0.171 |
| reduceWide | `$sum + strlen(str_replace('user/', '', $r['path']))` | 138.32 | 21.83 | 105.28 | 1.314 | 0.207 |
| reduceBoth | `$sum + strlen(str_replace($r['token'], $r['label'], $r['path']))` | 209.09 | 29.02 | 133.76 | 1.563 | 0.217 |
| reduceCapture | `$sum + strlen(str_replace($needle, $label, $r['path']))` | 183.11 | 12.01 | 117.83 | 1.554 | 0.102 |
| reduceMatch | `$sum + (strlen(str_replace('/', '', $r['path'])) > 4 ? $r['id'] : 0)` | 180.01 | 29.70 | 123.98 | 1.452 | 0.240 |
