# Combining two arrays in callbacks

This PHP 8.4+ workload measures 16 maps, 12 filters, six queries and six
reductions over batches of 64 rows. The inputs include lists of varying
lengths, mixed and sparse keys, null values, optional arrays and nested
fields. All queries reach the last row or scan the full batch. Maps and
filters accumulate counts and checksum the final serialized result.
Queries accumulate IDs, keys or booleans. Reductions sum counts, selected
values or matching IDs.

The compiler checks both operands before it reads the buckets. For a full
result, `array_merge` uses PHPX's two-array helper. Unpacking starts with a
fresh table so a previous unset cannot change the next insertion index.
`array_replace` duplicates the first table and overwrites matching keys.

A count starts from the sum of the input sizes and subtracts collisions.
Two packed lists need no collision scan for merging or unpacking. A string
key read probes the second input first. A null value there masks the first
input. An integer read after `array_replace` follows the same lookup rule.
Merging or unpacking reindexes integers, so an indexed read walks numeric
entries in order and stops at the requested position.

The [runtime test](../../tests/compiler/operator/merge-callbacks.phpt)
covers references, holes, negative keys, null overwrites, short circuits,
callbacks with overloaded reads, iterators, missing keys and invalid operands.
The [compiler test](../../phpunit/src/MergeCallbackTest.php) checks the
generated loops and fallback for dynamic keys, extra arguments, nonempty
defaults and unpacking interleaved with other items.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/merge-callbacks/workload.php -O2 --job 1 --build-dir build/mergecb-before -o mergecb-before
php bin/tpc.php benchmark/merge-callbacks/workload.php -O2 --job 1 --build-dir build/mergecb-after -o mergecb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./mergecb-before ./mergecb-after --workload merge-callbacks --rounds 15 --iterations 15625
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
ldd ./mergecb-before ./mergecb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, callback shape and host load.

Before the change, 40 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.650 for
`mapFields`. The geometric mean of the time ratios changed from 1.545 to 0.252.

The maximum of the 600 same-round ratios was 0.933. A separate five-round
screen using 1,536 batches and the compiler immediately before this change
found all 40 cases above 1.30, with a maximum of 2.180. The table uses the
15-round comparison against `fad5ae50`. All 74 earlier workloads produced
byte-identical main C++ files before and after this change.

| Case | Return expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| mapList | `array_merge($r['items'], $r['more'])` | 173.77 | 57.52 | 100.15 | 1.735 | 0.574 |
| mapFields | `array_merge($r['fields'], $r['patch'])` | 195.46 | 91.24 | 140.37 | 1.392 | 0.650 |
| mapPatch | `array_replace($r['fields'], $r['patch'])` | 214.39 | 87.07 | 135.26 | 1.585 | 0.644 |
| mapSpread | `[...$r['items'], ...$r['more']]` | 201.78 | 68.07 | 106.40 | 1.896 | 0.640 |
| mapRecord | `[...$r['fields'], ...$r['patch']]` | 234.44 | 93.55 | 144.51 | 1.622 | 0.647 |
| mapReplaceList | `array_replace($r['items'], $r['more'])` | 172.72 | 69.36 | 114.20 | 1.512 | 0.607 |
| mapDefault | `array_merge(($r['extra'] ?? []), $r['items'])` | 180.29 | 58.67 | 105.15 | 1.715 | 0.558 |
| mapOverride | `array_merge($r['patch'], $r['fields'])` | 203.65 | 83.63 | 134.77 | 1.511 | 0.621 |
| mapNested | `array_merge($r['meta']['fields'], $r['patch'])` | 223.39 | 96.41 | 160.30 | 1.394 | 0.601 |
| mapOptional | `[...($r['extra'] ?? []), ...$r['items']]` | 205.95 | 79.37 | 126.33 | 1.630 | 0.628 |
| mapReplaceDefault | `array_replace(($r['extra'] ?? []), $r['patch'])` | 214.34 | 89.77 | 140.97 | 1.520 | 0.637 |
| mapSpreadMixed | `[...$r['fields'], ...$r['items']]` | 227.12 | 83.80 | 130.54 | 1.740 | 0.642 |
| mapFirst | `array_merge($r['items'], $r['more'])[0] ?? 0` | 202.00 | 24.02 | 112.48 | 1.796 | 0.214 |
| mapId | `array_merge($r['patch'], $r['fields'])['id'] ?? 0` | 228.75 | 33.59 | 149.15 | 1.534 | 0.225 |
| mapSecond | `[...$r['items'], ...$r['more']][1] ?? 0` | 238.69 | 24.37 | 122.97 | 1.941 | 0.198 |
| mapCount | `count(array_merge($r['fields'], $r['patch']))` | 198.29 | 31.12 | 140.35 | 1.413 | 0.222 |
| filterList | `count(array_merge($r['items'], $r['more'])) >= 6` | 174.66 | 20.16 | 115.81 | 1.508 | 0.174 |
| filterMixed | `count(array_merge($r['fields'], $r['patch'])) > 4` | 209.25 | 32.69 | 148.72 | 1.407 | 0.220 |
| filterReplace | `count(array_replace($r['fields'], $r['patch'])) === 4` | 207.55 | 31.98 | 146.74 | 1.414 | 0.218 |
| filterSpread | `count([...$r['items'], ...$r['more']]) < 5` | 203.80 | 13.42 | 115.84 | 1.759 | 0.116 |
| filterRecord | `count([...$r['fields'], ...$r['patch']]) !== 4` | 238.10 | 33.53 | 155.57 | 1.531 | 0.216 |
| filterOptional | `count(array_merge(($r['extra'] ?? []), $r['items'])) >= 3` | 182.39 | 20.99 | 120.60 | 1.512 | 0.174 |
| filterDefault | `count([...($r['extra'] ?? []), ...$r['items']]) === 0` | 212.71 | 13.15 | 135.70 | 1.567 | 0.097 |
| filterIndex | `isset(array_merge($r['items'], $r['more'])[4])` | 183.39 | 27.45 | 120.53 | 1.522 | 0.228 |
| filterSparse | `isset(array_replace($r['fields'], $r['patch'])[8])` | 208.58 | 22.16 | 148.36 | 1.406 | 0.149 |
| filterNamed | `isset([...$r['fields'], ...$r['patch']]['name'])` | 243.45 | 25.87 | 155.05 | 1.570 | 0.167 |
| filterBoth | `$r['active'] && count(array_replace($r['items'], $r['more'])) >= 4` | 164.94 | 23.22 | 117.76 | 1.401 | 0.197 |
| filterCompare | `count(array_merge($r['fields'], $r['patch'])) === count(array_replace($r['fields'], $r['patch']))` | 367.67 | 57.38 | 248.58 | 1.479 | 0.231 |
| anyLate | `count(array_merge($r['items'], $r['more'])) >= 13 && $k > 0` | 172.44 | 15.85 | 114.28 | 1.509 | 0.139 |
| anyMiss | `isset(array_merge($r['fields'], $r['patch'])['missing']) \|\| $k > 64` | 220.27 | 30.82 | 165.28 | 1.333 | 0.186 |
| allLate | `count([...$r['items'], ...$r['more']]) < 13 && $k < 64` | 209.26 | 15.51 | 129.17 | 1.620 | 0.120 |
| allFull | `isset(array_replace($r['patch'], $r['fields'])['id']) && $k < 64` | 207.91 | 24.23 | 154.31 | 1.347 | 0.157 |
| findLate | `isset([...$r['fields'], ...$r['patch']]['final']) && $k > 0` | 251.01 | 30.84 | 166.05 | 1.512 | 0.186 |
| keyMiss | `count(array_replace($r['fields'], $r['patch'])) > 12 \|\| $k > 64` | 206.52 | 28.60 | 152.23 | 1.357 | 0.188 |
| reduceList | `$sum + count(array_merge($r['items'], $r['more']))` | 168.65 | 12.32 | 112.07 | 1.505 | 0.110 |
| reduceMixed | `$sum + count(array_merge($r['fields'], $r['patch']))` | 206.03 | 23.30 | 155.99 | 1.321 | 0.149 |
| reduceReplace | `$sum + count(array_replace($r['fields'], $r['patch']))` | 206.59 | 26.93 | 153.54 | 1.346 | 0.175 |
| reduceFirst | `$sum + (array_merge($r['items'], $r['more'])[0] ?? 0)` | 211.28 | 17.89 | 119.79 | 1.764 | 0.149 |
| reduceId | `$sum + (array_replace($r['patch'], $r['fields'])['id'] ?? 0)` | 254.24 | 23.62 | 160.34 | 1.586 | 0.147 |
| reduceSelected | `$sum + (isset([...$r['items'], ...$r['more']][3]) ? $r['id'] : 0)` | 259.67 | 24.19 | 135.98 | 1.910 | 0.178 |
