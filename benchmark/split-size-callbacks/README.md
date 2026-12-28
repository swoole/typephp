# Counting split fields and measuring their byte lengths in callbacks

This PHP 8.4+ workload covers 14 filters, 14 maps, six queries and six
reductions. Each batch contains 64 rows with empty fields, the string
`'0'`, missing or null notes, repeated separators and a final matching
record. Queries scan to the last row or miss completely. Maps and filters
accumulate output counts and checksum the final serialized array. Queries
accumulate IDs, keys or boolean results. Reductions sum counts, lengths or
matching IDs.

For a string input and a literal separator, the compiler can use PHPX's
`explodeCount` inside a callback for `count` and `sizeof`. For `strlen`
of an indexed field it scans a string view and returns the byte length.
Both paths avoid allocating the array of fields. A positive limit keeps
the remaining bytes in the last field. A negative limit drops trailing
fields. A missing field with a literal string default uses the byte length
of that default. An empty field has length zero.

The input must still be valid when the limit determines the answer.
The [runtime test](../../tests/compiler/operator/split-size-callbacks.phpt)
checks binary strings and separators, limits, short circuits, overloaded
offsets, exceptions and missing input warnings. The
[compiler test](../../phpunit/src/SplitSizeCallbackTest.php) checks that
dynamic limits and separators, recursive counts and potentially missing
direct reads keep the ordinary callback.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/split-size-callbacks/workload.php -O2 --job 1 --build-dir build/sizecb-before -o sizecb-before
php bin/tpc.php benchmark/split-size-callbacks/workload.php -O2 --job 1 --build-dir build/sizecb-after -o sizecb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./sizecb-before ./sizecb-after --workload split-size-callbacks --rounds 15 --iterations 15625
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
ldd ./sizecb-before ./sizecb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 37 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.451 for
`mapRecord`. The geometric mean of the time ratios changed from 1.460 to 0.203.

The maximum of the 600 same-round ratios was 0.464. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found 28 cases above 1.30, with a maximum of 1.774. The table uses the
15-round comparison against `fad5ae50`. All 65 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| filterCount | `count(explode(':', $r['path'])) > 1` | 169.58 | 29.31 | 128.05 | 1.324 | 0.229 |
| filterFew | `count(explode(':', $r['path'])) <= 2` | 169.65 | 27.65 | 127.21 | 1.334 | 0.217 |
| filterExact | `sizeof(explode(':', $r['path'])) === 3` | 191.11 | 26.90 | 126.19 | 1.514 | 0.213 |
| filterWide | `count(explode('::', $r['wide'])) !== 2` | 171.39 | 37.27 | 132.00 | 1.298 | 0.282 |
| filterLimit | `count(explode(':', $r['path'], 2)) === 2` | 169.32 | 27.85 | 128.05 | 1.322 | 0.217 |
| filterDrop | `count(explode(':', $r['path'], -1)) >= 1` | 176.10 | 29.16 | 131.39 | 1.340 | 0.222 |
| filterFirst | `strlen(explode(':', $r['path'])[0]) === 4` | 200.82 | 24.52 | 131.39 | 1.528 | 0.187 |
| filterSecond | `strlen(explode(':', $r['path'])[1] ?? '') > 0` | 223.52 | 29.99 | 135.51 | 1.649 | 0.221 |
| filterTail | `strlen(explode(':', $r['path'], 2)[1] ?? '') > 3` | 227.25 | 21.98 | 141.91 | 1.601 | 0.155 |
| filterMissing | `strlen(explode(':', $r['path'])[2] ?? '-') === 1` | 219.63 | 37.25 | 142.49 | 1.541 | 0.261 |
| filterDefault | `count(explode(':', $r['note'] ?? '')) > 1` | 160.75 | 25.42 | 119.88 | 1.341 | 0.212 |
| filterOptional | `strlen(explode(':', $r['note'] ?? '')[1] ?? '') >= 2` | 207.97 | 22.17 | 132.01 | 1.575 | 0.168 |
| filterBoth | `$r['active'] && count(explode(':', $r['path'])) === 2` | 147.38 | 23.94 | 112.60 | 1.309 | 0.213 |
| filterCompare | `strlen(explode(':', $r['path'])[0]) > strlen(explode(':', $r['path'])[1] ?? '')` | 368.45 | 42.03 | 236.82 | 1.556 | 0.177 |
| mapCount | `count(explode(':', $r['path']))` | 159.48 | 25.94 | 114.98 | 1.387 | 0.226 |
| mapLimited | `sizeof(explode(':', $r['path'], 2))` | 180.01 | 26.28 | 114.50 | 1.572 | 0.230 |
| mapWide | `count(explode('::', $r['wide']))` | 163.37 | 36.67 | 121.82 | 1.341 | 0.301 |
| mapDrop | `count(explode(':', $r['path'], -1))` | 161.98 | 27.03 | 119.54 | 1.355 | 0.226 |
| mapOptional | `count(explode(':', $r['note'] ?? ''))` | 153.87 | 28.44 | 110.38 | 1.394 | 0.258 |
| mapFirst | `strlen(explode(':', $r['path'])[0])` | 189.72 | 22.69 | 119.67 | 1.585 | 0.190 |
| mapSecond | `strlen(explode(':', $r['path'])[1] ?? '-')` | 212.05 | 31.40 | 127.93 | 1.658 | 0.245 |
| mapTail | `strlen(explode(':', $r['path'], 2)[1] ?? '')` | 215.57 | 25.08 | 127.70 | 1.688 | 0.196 |
| mapSpan | `strlen(explode('::', $r['wide'], 2)[1] ?? '')` | 224.77 | 24.70 | 138.86 | 1.619 | 0.178 |
| mapThird | `strlen(explode(':', $r['path'], -1)[1] ?? '')` | 217.15 | 36.18 | 133.91 | 1.622 | 0.270 |
| mapCheck | `count(explode(':', $r['path'])) > 1` | 159.05 | 26.81 | 117.16 | 1.358 | 0.229 |
| mapChosen | `strlen(explode(':', $r['path'])[1] ?? '') > 0 ? $r['id'] : 0` | 230.53 | 37.18 | 136.68 | 1.687 | 0.272 |
| mapPair | `[count(explode(':', $r['path'])), strlen(explode(':', $r['path'])[0])]` | 335.99 | 67.72 | 245.34 | 1.369 | 0.276 |
| mapRecord | `['id' => $r['id'], 'size' => count(explode(':', $r['path']))]` | 244.27 | 76.99 | 170.60 | 1.432 | 0.451 |
| anyLate | `strlen(explode(':', $r['path'])[1] ?? '') === 4 && $k > 0` | 226.34 | 22.32 | 140.46 | 1.611 | 0.159 |
| anyMiss | `count(explode(':', $r['path'])) > 3 \|\| $k > 64` | 166.51 | 20.25 | 125.92 | 1.322 | 0.161 |
| allLate | `strlen(explode(':', $r['path'])[1] ?? '') < 4 && $k < 64` | 220.91 | 23.05 | 149.05 | 1.482 | 0.155 |
| allFull | `count(explode('::', $r['wide'])) <= 3 && $k < 64` | 173.40 | 28.92 | 135.92 | 1.276 | 0.213 |
| findLate | `strlen(explode('::', $r['wide'])[1] ?? '') >= 4 && $k >= 0` | 228.32 | 23.49 | 146.24 | 1.561 | 0.161 |
| keyMiss | `count(explode(':', $r['path'], -1)) >= 3 \|\| $k > 100` | 169.41 | 19.96 | 140.26 | 1.208 | 0.142 |
| reduceCount | `$sum + count(explode(':', $r['path']))` | 167.78 | 20.18 | 126.86 | 1.323 | 0.159 |
| reduceSize | `$sum + sizeof(explode('::', $r['wide'], 2))` | 197.59 | 22.56 | 134.37 | 1.470 | 0.168 |
| reduceFirst | `$sum + strlen(explode(':', $r['path'])[0])` | 194.42 | 14.21 | 133.84 | 1.453 | 0.106 |
| reduceSecond | `$sum + strlen(explode(':', $r['path'])[1] ?? '')` | 218.14 | 22.44 | 140.69 | 1.551 | 0.160 |
| reduceTail | `$sum + strlen(explode(':', $r['path'], 2)[1] ?? '')` | 223.18 | 16.66 | 139.61 | 1.599 | 0.119 |
| reduceMatch | `$sum + (count(explode(':', $r['path'])) >= 2 ? $r['id'] : 0)` | 196.50 | 26.93 | 132.74 | 1.480 | 0.203 |
