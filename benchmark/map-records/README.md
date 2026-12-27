# Mapping rows to new arrays

Each batch contains 64 records. The `list` group uses contiguous integer
keys and the `keyed` group uses string keys. Each group builds ten packed
arrays and ten named records, including reordered and renamed fields,
nested reads, optional fields, transformed text and calculated totals.
The checksum counts all results and includes the CRC of the final
serialized array so it covers inner and outer keys, values and order.

The compiler handles a single input array and an arrow function that
returns an array literal. It writes eligible entries in source order and
transfers the finished array to the output. A guard miss releases the
partial record and all completed rows before invoking the ordinary
callback. The [runtime test](../../tests/compiler/operator/map-records.phpt)
covers references, copy on write, overflow, missing keys, overloaded
offsets and type errors. The [compiler test](../../phpunit/src/MapRecordTest.php)
checks that dynamic, duplicate or numeric-string keys, unpacking and
updates use the ordinary path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/map-records/workload.php -O2 --job 1 --build-dir build/records-before -o records-before
php bin/tpc.php benchmark/map-records/workload.php -O2 --job 1 --build-dir build/records-after -o records-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./records-before ./records-after --workload map-records --rounds 15 --iterations 8192
```

Choose an available CPU or omit `taskset`. Each round processes 8,192
batches (524,288 output arrays per case). The runner rotates all three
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
ldd ./records-before ./records-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 40 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.740 for
`keyedTriple`. The geometric mean of the time ratios changed from 1.544 to 0.616.

All 40 optimized medians were lower than both comparison medians.

## Related checks

Initializing the payload of temporary null and boolean defaults removed
a compiler warning. This changed the C++ emitted for two of 48 earlier
workloads. The other 46 stayed byte-identical. In a nine-round check
with 15,625 batches, all 40 [filter cases](../row-filters/README.md)
passed (highest ratio 1.072). In [row type checks](../row-types/README.md),
`list` and `number` exceeded the limit at 1.665 and 1.337.

A dense counting loop can now reuse a field read for two tests on the
same literal path. Only the row type workload changed in the second
comparison of generated code. The [compiler test](../../phpunit/src/RowTypeTest.php)
checks that different fields and dynamic keys keep their separate reads.
The runtime fixture checks the final loop variable and the calls made to
`ArrayAccess`.

The follow-up `row-types` run compared builds immediately before and
after adding the shared read.
These are 15-round medians for 31,250 batches. All 40 checksums matched
and the largest ratio was 1.169 for `set`.

| Case | Before (ms) | After (ms) | Zend (ms) | After/Zend |
| --- | ---: | ---: | ---: | ---: |
| positive | 45.03 | 13.86 | 40.44 | 0.343 |
| list | 54.45 | 14.12 | 40.85 | 0.346 |
| number | 61.68 | 14.17 | 53.90 | 0.263 |
| key | 55.91 | 15.26 | 50.07 | 0.305 |

## Record mapping times

| Case | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listPair | `[$r['id'], $r['name']]` | 85.45 | 34.13 | 54.10 | 1.579 | 0.631 |
| listReverse | `[$r['name'], $r['id']]` | 81.53 | 35.18 | 50.97 | 1.600 | 0.690 |
| listTriple | `[$r['id'], $r['name'], $r['active']]` | 100.35 | 45.93 | 68.35 | 1.468 | 0.672 |
| listCoordinates | `[$r['meta']['x'], $r['meta']['y']]` | 100.38 | 39.15 | 62.34 | 1.610 | 0.628 |
| listOptional | `[$r['id'], $r['tag'] ?? '']` | 91.23 | 40.50 | 68.24 | 1.337 | 0.593 |
| listClean | `[$r['id'], trim($r['name'])]` | 112.31 | 44.95 | 66.18 | 1.697 | 0.679 |
| listLower | `[$r['id'], strtolower(trim($r['name']))]` | 132.08 | 46.92 | 92.95 | 1.421 | 0.505 |
| listTotal | `[$r['id'], $r['qty'] * $r['price']]` | 99.09 | 36.75 | 57.07 | 1.736 | 0.644 |
| listStats | `[$r['qty'] + 1, $r['price'] * 2]` | 96.18 | 34.02 | 56.54 | 1.701 | 0.602 |
| listFlags | `[$r['active'], $r['tag'] ?? null, $r['qty']]` | 112.51 | 46.00 | 72.88 | 1.544 | 0.631 |
| listRecord | `['id' => $r['id'], 'name' => $r['name']]` | 88.97 | 38.06 | 58.09 | 1.532 | 0.655 |
| listRename | `['value' => $r['id'], 'label' => $r['name']]` | 91.92 | 36.88 | 58.16 | 1.581 | 0.634 |
| listStatus | `['id' => $r['id'], 'active' => $r['active'], 'name' => $r['name']]` | 115.92 | 49.52 | 78.96 | 1.468 | 0.627 |
| listPoint | `['x' => $r['meta']['x'], 'y' => $r['meta']['y']]` | 112.58 | 44.83 | 74.39 | 1.513 | 0.603 |
| listDefault | `['id' => $r['id'], 'tag' => $r['tag'] ?? 'none']` | 108.20 | 37.12 | 65.75 | 1.646 | 0.565 |
| listText | `['id' => $r['id'], 'text' => trim($r['name'])]` | 127.19 | 50.91 | 73.63 | 1.727 | 0.691 |
| listSlug | `['id' => $r['id'], 'slug' => strtolower(trim($r['name']))]` | 136.95 | 51.02 | 99.39 | 1.378 | 0.513 |
| listInvoice | `['id' => $r['id'], 'total' => $r['qty'] * $r['price']]` | 112.16 | 40.59 | 62.71 | 1.789 | 0.647 |
| listLengths | `['name' => $r['name'], 'len' => strlen($r['name'])]` | 87.18 | 36.50 | 62.03 | 1.406 | 0.588 |
| listMeta | `['id' => $r['id'], 'meta' => $r['meta']]` | 92.53 | 36.01 | 56.74 | 1.631 | 0.635 |
| keyedPair | `[$r['id'], $r['name']]` | 89.36 | 36.31 | 57.10 | 1.565 | 0.636 |
| keyedReverse | `[$r['name'], $r['id']]` | 86.25 | 37.40 | 55.13 | 1.565 | 0.678 |
| keyedTriple | `[$r['id'], $r['name'], $r['active']]` | 103.48 | 49.21 | 66.46 | 1.557 | 0.740 |
| keyedCoordinates | `[$r['meta']['x'], $r['meta']['y']]` | 111.18 | 44.38 | 65.03 | 1.710 | 0.682 |
| keyedOptional | `[$r['id'], $r['tag'] ?? '']` | 99.37 | 38.58 | 65.22 | 1.524 | 0.592 |
| keyedClean | `[$r['id'], trim($r['name'])]` | 116.51 | 47.29 | 74.00 | 1.574 | 0.639 |
| keyedLower | `[$r['id'], strtolower(trim($r['name']))]` | 140.78 | 47.87 | 97.69 | 1.441 | 0.490 |
| keyedTotal | `[$r['id'], $r['qty'] * $r['price']]` | 104.74 | 37.04 | 61.56 | 1.701 | 0.602 |
| keyedStats | `[$r['qty'] + 1, $r['price'] * 2]` | 98.47 | 34.97 | 59.43 | 1.657 | 0.588 |
| keyedFlags | `[$r['active'], $r['tag'] ?? null, $r['qty']]` | 116.02 | 45.96 | 76.09 | 1.525 | 0.604 |
| keyedRecord | `['id' => $r['id'], 'name' => $r['name']]` | 89.74 | 40.03 | 66.41 | 1.351 | 0.603 |
| keyedRename | `['value' => $r['id'], 'label' => $r['name']]` | 90.72 | 40.51 | 59.64 | 1.521 | 0.679 |
| keyedStatus | `['id' => $r['id'], 'active' => $r['active'], 'name' => $r['name']]` | 115.76 | 50.67 | 74.39 | 1.556 | 0.681 |
| keyedPoint | `['x' => $r['meta']['x'], 'y' => $r['meta']['y']]` | 105.77 | 43.32 | 74.39 | 1.422 | 0.582 |
| keyedDefault | `['id' => $r['id'], 'tag' => $r['tag'] ?? 'none']` | 104.46 | 39.35 | 72.34 | 1.444 | 0.544 |
| keyedText | `['id' => $r['id'], 'text' => trim($r['name'])]` | 120.53 | 51.36 | 81.36 | 1.481 | 0.631 |
| keyedSlug | `['id' => $r['id'], 'slug' => strtolower(trim($r['name']))]` | 142.37 | 51.42 | 100.34 | 1.419 | 0.512 |
| keyedInvoice | `['id' => $r['id'], 'total' => $r['qty'] * $r['price']]` | 109.17 | 43.23 | 67.59 | 1.615 | 0.640 |
| keyedLengths | `['name' => $r['name'], 'len' => strlen($r['name'])]` | 92.48 | 38.16 | 66.73 | 1.386 | 0.572 |
| keyedMeta | `['id' => $r['id'], 'meta' => $r['meta']]` | 98.82 | 38.72 | 63.50 | 1.556 | 0.610 |
