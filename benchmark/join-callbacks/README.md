# Joining arrays in callbacks

This PHP 8.4+ workload covers 16 maps, 12 filters, six queries and six
reductions. Each batch contains 64 rows with string lists, integer IDs,
empty and single-element lists, nested fields and optional labels.
Separators can be literals, captured variables or fields of the current
row. Queries reach the last row or scan the entire batch. Filters and
maps accumulate output counts and checksum the final serialized array.
Queries accumulate IDs, keys or boolean results. Reductions sum byte
lengths or matching IDs.

For `implode` and `join`, the compiler checks that the separator is a
string and the list contains only strings and integers. Maps can then
call `php_implode` directly on the output slot. When the caller only
needs `strlen`, the generated loop adds byte lengths, including signs
and separators between entries, without building a string. Other values
use the ordinary callback so that casts and warnings occur only once.

The [runtime test](../../tests/compiler/operator/join-callbacks.phpt)
covers embedded zero bytes, sparse lists, integer limits, key preservation,
overloaded offsets, short circuits, string conversion and missing fields.
The [compiler test](../../phpunit/src/JoinCallbackTest.php) checks direct
result writes, byte length calculations, captures and fallback for
computed arguments or nonempty defaults.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/join-callbacks/workload.php -O2 --job 1 --build-dir build/joincb-before -o joincb-before
php bin/tpc.php benchmark/join-callbacks/workload.php -O2 --job 1 --build-dir build/joincb-after -o joincb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./joincb-before ./joincb-after --workload join-callbacks --rounds 15 --iterations 15625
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
ldd ./joincb-before ./joincb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 40 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.713 for
`mapPair`. The geometric mean of the time ratios changed from 1.562 to 0.270.

The maximum of the 600 same-round ratios was 0.780. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found all 40 cases above 1.30, with a maximum of 1.975. The table uses the
15-round comparison against `fad5ae50`. All 69 earlier workloads produced
byte-identical C++ before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapTags | `implode(',', $r['tags'])` | 132.48 | 40.46 | 75.33 | 1.759 | 0.537 |
| mapAlias | `join(':', $r['tags'])` | 126.86 | 41.24 | 77.83 | 1.630 | 0.530 |
| mapBare | `implode($r['tags'])` | 151.26 | 43.01 | 73.62 | 2.055 | 0.584 |
| mapWide | `implode(' / ', $r['tags'])` | 139.77 | 43.61 | 77.35 | 1.807 | 0.564 |
| mapNested | `implode('/', $r['meta']['tags'])` | 149.51 | 46.65 | 86.99 | 1.719 | 0.536 |
| mapDefault | `implode(',', $r['labels'] ?? [])` | 121.65 | 30.07 | 77.58 | 1.568 | 0.388 |
| mapField | `implode($r['sep'], $r['tags'])` | 153.72 | 48.76 | 87.14 | 1.764 | 0.560 |
| mapCapture | `join($glue, $r['tags'])` | 153.84 | 43.55 | 87.38 | 1.761 | 0.498 |
| mapIds | `implode(',', $r['ids'])` | 142.52 | 57.97 | 93.37 | 1.526 | 0.621 |
| mapChosen | `$r['active'] ? implode('-', $r['tags']) : ''` | 126.41 | 36.08 | 77.84 | 1.624 | 0.464 |
| mapSize | `strlen(implode(',', $r['tags']))` | 125.79 | 21.41 | 77.75 | 1.618 | 0.275 |
| mapWideSize | `strlen(join('::', $r['tags']))` | 129.08 | 21.60 | 85.16 | 1.516 | 0.254 |
| mapFieldSize | `strlen(implode($r['sep'], $r['tags']))` | 146.92 | 25.83 | 92.48 | 1.589 | 0.279 |
| mapCheck | `strlen(implode($r['tags'])) > 4` | 146.57 | 22.25 | 79.87 | 1.835 | 0.279 |
| mapPair | `[implode('/', $r['tags']), implode(',', $r['ids'])]` | 295.98 | 129.31 | 181.38 | 1.632 | 0.713 |
| mapRecord | `['id' => $r['id'], 'label' => implode(' ', $r['tags'])]` | 215.34 | 86.82 | 130.59 | 1.649 | 0.665 |
| filterLong | `strlen(implode(',', $r['tags'])) > 5` | 135.17 | 21.47 | 90.55 | 1.493 | 0.237 |
| filterBare | `strlen(implode($r['tags'])) === 0` | 160.74 | 17.44 | 85.15 | 1.888 | 0.205 |
| filterShort | `strlen(join('-', $r['tags'])) <= 4` | 135.58 | 20.58 | 92.43 | 1.467 | 0.223 |
| filterWide | `strlen(implode(' / ', $r['tags'])) >= 8` | 134.49 | 22.86 | 95.80 | 1.404 | 0.239 |
| filterField | `strlen(implode($r['sep'], $r['tags'])) > 6` | 156.55 | 23.81 | 106.33 | 1.472 | 0.224 |
| filterCapture | `strlen(implode($glue, $r['tags'])) < 7` | 155.23 | 20.49 | 104.21 | 1.490 | 0.197 |
| filterDefault | `strlen(implode(',', $r['labels'] ?? [])) !== 0` | 133.66 | 14.26 | 91.18 | 1.466 | 0.156 |
| filterNested | `strlen(implode('/', $r['meta']['tags'])) === 5` | 150.65 | 22.91 | 104.81 | 1.437 | 0.219 |
| filterIds | `strlen(implode(',', $r['ids'])) >= 8` | 148.89 | 37.44 | 114.32 | 1.302 | 0.328 |
| filterCompare | `strlen(implode('-', $r['tags'])) > count($r['tags'])` | 158.04 | 28.49 | 103.51 | 1.527 | 0.275 |
| filterBoth | `$r['active'] && strlen(join(':', $r['tags'])) > 3` | 134.29 | 22.54 | 95.61 | 1.405 | 0.236 |
| filterMulti | `strlen(implode(',', $r['tags'])) > strlen(implode($r['tags']))` | 231.25 | 33.98 | 131.00 | 1.765 | 0.259 |
| anyLate | `strlen(implode('/', $r['tags'])) > 10 && $k > 0` | 132.80 | 14.91 | 94.48 | 1.406 | 0.158 |
| anyMiss | `strlen(join($glue, $r['tags'])) > 20 \|\| $k > 64` | 149.81 | 15.30 | 112.38 | 1.333 | 0.136 |
| allLate | `strlen(implode($r['tags'])) < 12 && $k < 64` | 153.44 | 13.32 | 102.38 | 1.499 | 0.130 |
| allFull | `strlen(implode($r['sep'], $r['tags'])) <= 20 && $k < 64` | 159.26 | 20.05 | 112.10 | 1.421 | 0.179 |
| findLate | `strlen(join('/', $r['tags'])) === 15 && $k >= 0` | 137.95 | 16.39 | 96.32 | 1.432 | 0.170 |
| keyMiss | `strlen(implode(',', $r['labels'] ?? [])) > 19 \|\| $k > 64` | 133.32 | 10.55 | 94.43 | 1.412 | 0.112 |
| reduceTags | `$sum + strlen(implode(',', $r['tags']))` | 132.90 | 10.81 | 89.70 | 1.482 | 0.120 |
| reduceBare | `$sum + strlen(implode($r['tags']))` | 152.35 | 12.34 | 85.02 | 1.792 | 0.145 |
| reduceField | `$sum + strlen(implode($r['sep'], $r['tags']))` | 152.36 | 20.26 | 106.42 | 1.432 | 0.190 |
| reduceCapture | `$sum + strlen(join($glue, $r['tags']))` | 153.20 | 15.02 | 106.61 | 1.437 | 0.141 |
| reduceIds | `$sum + strlen(implode(',', $r['ids']))` | 140.20 | 24.04 | 103.55 | 1.354 | 0.232 |
| reduceMatch | `$sum + (strlen(implode('/', $r['tags'])) > 4 ? $r['id'] : 0)` | 160.51 | 18.63 | 95.55 | 1.680 | 0.195 |
