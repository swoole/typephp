# Array projections in foreach loops

These 40 loops process batches of 64 rows. Eight append arrays, six sum
counts, 16 read a single value with `??` and ten use `isset`. Inputs include
lists, mixed and sparse keys, nested fields and missing or null fields.
The copy cases count the rows in each batch and checksum the final
serialized output. The other cases accumulate the selected values.

For stable locals and literal field paths the compiler can read the source
array directly. A reverse lookup with a string key or a preserved integer
key uses the original bucket. For a slice, offsets count live entries.
Reindexing consumes a position for each integer key and leaves string
keys intact. Packed lists without holes allow direct indexed reads.

Counting a reversed array or a slice uses the input size and bounds.
Strict key searches compare literal values during iteration. When the
caller needs a complete array the compiler can reuse the writers for
[slices](../slice-callbacks/README.md) and
[other projections](../transform-callbacks/README.md), keeping the full
result zval so immutable empty arrays remain safe to share.

A failed guard calls the builtin with an owned input. Source reads still
report missing keys unless explicitly coalesced. The final lookup can
remain silent independently. The [runtime test](../../tests/compiler/operator/row-array-views.phpt)
checks reference behavior, optional fields, writes after projection,
warnings, invalid types and ArrayAccess. The
[compiler test](../../phpunit/src/RowArrayViewTest.php) checks the
generated loops and exclusions for dynamic or effectful arguments.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-array-views/workload.php -O2 --job 1 --build-dir build/rowview-before -o rowview-before
php bin/tpc.php benchmark/row-array-views/workload.php -O2 --job 1 --build-dir build/rowview-after -o rowview-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./rowview-before ./rowview-after --workload row-array-views --rounds 15 --iterations 15625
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
ldd ./rowview-before ./rowview-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 31 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.034 for
`copyValues`. The geometric mean of the time ratios changed from 1.399 to 0.450.

The highest of the 600 same-round ratios was 1.183. In an earlier version
that still copied the field before projecting keys and values, one
`copyKeys` sample reached 1.313 with a median ratio of 0.976. The table
below covers the full 15-round run after removing that field copy.

A separate five-round screen using 1,536 batches and the compiler
immediately before this change found 31 cases above 1.30, with a maximum
of 2.049. Of 77 earlier workloads, 74 produced byte-identical main C++
files. The differences in array-fields, nested-fields and column-fields
were in fallback expressions for counts of keys or values and temporary
numbering.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copyKeys | `array_keys($r['fields'])` | 61.87 | 60.31 | 60.78 | 1.018 | 0.992 |
| copyValues | `array_values($r['fields'])` | 57.09 | 55.64 | 53.81 | 1.061 | 1.034 |
| copyMatch | `array_keys($r['fields'], 1, true)` | 92.49 | 52.69 | 66.56 | 1.390 | 0.792 |
| copyReverse | `array_reverse($r['items'])` | 46.01 | 50.16 | 57.56 | 0.799 | 0.871 |
| copyKeep | `array_reverse($r['fields'], true)` | 110.41 | 73.86 | 83.53 | 1.322 | 0.884 |
| copySlice | `array_slice($r['items'], 1, 3)` | 49.15 | 47.72 | 59.50 | 0.826 | 0.802 |
| copySparse | `array_slice($r['fields'], 1, null, true)` | 100.93 | 52.31 | 68.11 | 1.482 | 0.768 |
| copyDefault | `array_values($r['extra'] ?? [])` | 75.13 | 40.65 | 48.30 | 1.555 | 0.842 |
| countReverse | `count(array_reverse($r['items']))` | 60.73 | 13.51 | 48.58 | 1.250 | 0.278 |
| countKeep | `count(array_reverse($r['fields'], true))` | 98.45 | 17.36 | 72.13 | 1.365 | 0.241 |
| countSlice | `count(array_slice($r['fields'], 1, null, true))` | 91.67 | 16.43 | 57.59 | 1.592 | 0.285 |
| countDefault | `count(array_slice($r['extra'] ?? [], -2, 1))` | 13.97 | 12.98 | 55.03 | 0.254 | 0.236 |
| countMatch | `count(array_keys($r['fields'], 1, true))` | 88.20 | 19.34 | 56.06 | 1.573 | 0.345 |
| countNested | `count(array_keys($r['meta']['fields'], null, true))` | 93.75 | 21.67 | 54.25 | 1.728 | 0.399 |
| readValues | `array_values($r['fields'])[0] ?? 0` | 99.94 | 33.81 | 56.24 | 1.777 | 0.601 |
| readSecond | `array_values($r['fields'])[1] ?? 0` | 100.17 | 37.49 | 57.35 | 1.747 | 0.654 |
| readNested | `array_values($r['meta']['fields'])[0] ?? 0` | 120.52 | 36.85 | 65.60 | 1.837 | 0.562 |
| readDefault | `array_values($r['extra'] ?? [])[1] ?? 0` | 101.34 | 31.67 | 54.44 | 1.861 | 0.582 |
| readLast | `array_reverse($r['items'])[0] ?? 0` | 92.24 | 30.94 | 62.51 | 1.476 | 0.495 |
| readPenultimate | `array_reverse($r['items'])[1] ?? 0` | 92.68 | 30.58 | 61.82 | 1.499 | 0.495 |
| readMixed | `array_reverse($r['fields'])[0] ?? 0` | 146.16 | 36.54 | 75.58 | 1.934 | 0.483 |
| readNamed | `array_reverse($r['fields'])['id'] ?? 0` | 151.05 | 40.23 | 77.59 | 1.947 | 0.518 |
| readKeep | `array_reverse($r['fields'], true)[0] ?? 0` | 135.70 | 38.08 | 83.50 | 1.625 | 0.456 |
| readIndex | `array_keys($r['items'])[1] ?? 0` | 102.70 | 31.27 | 52.86 | 1.943 | 0.592 |
| readSlice | `array_slice($r['items'], 1, 3)[0] ?? 0` | 88.00 | 30.82 | 66.04 | 1.332 | 0.467 |
| readTail | `array_slice($r['items'], -2)[1] ?? 0` | 85.51 | 30.52 | 62.48 | 1.369 | 0.488 |
| readCut | `array_slice($r['fields'], 0, 2)[0] ?? 0` | 152.39 | 32.97 | 78.96 | 1.930 | 0.418 |
| readField | `array_slice($r['fields'], 0, 2)['id'] ?? 0` | 159.22 | 37.96 | 79.57 | 2.001 | 0.477 |
| readPreserve | `array_slice($r['fields'], 1, null, true)[8] ?? 0` | 124.02 | 36.34 | 69.03 | 1.797 | 0.526 |
| readOptional | `array_slice($r['extra'] ?? [], 0, 2)[0] ?? 0` | 119.55 | 33.02 | 74.15 | 1.612 | 0.445 |
| hasKeys | `isset(array_keys($r['fields'])[1])` | 85.45 | 20.23 | 63.89 | 1.338 | 0.317 |
| hasMatch | `isset(array_keys($r['fields'], 1, true)[0])` | 97.23 | 18.44 | 68.89 | 1.411 | 0.268 |
| hasNull | `isset(array_keys($r['fields'], null, true)[0])` | 90.40 | 19.60 | 60.42 | 1.496 | 0.324 |
| hasValues | `isset(array_values($r['fields'])[1])` | 74.15 | 21.54 | 59.91 | 1.238 | 0.360 |
| hasReverse | `isset(array_reverse($r['items'])[2])` | 65.92 | 18.34 | 63.97 | 1.031 | 0.287 |
| hasKeep | `isset(array_reverse($r['fields'], true)[4])` | 114.35 | 20.85 | 83.82 | 1.364 | 0.249 |
| hasNamed | `isset(array_reverse($r['fields'])['name'])` | 131.54 | 23.36 | 77.83 | 1.690 | 0.300 |
| hasSlice | `isset(array_slice($r['items'], 1, 3)[1])` | 64.47 | 13.65 | 65.93 | 0.978 | 0.207 |
| hasField | `isset(array_slice($r['fields'], 1, null, true)['ok'])` | 109.59 | 20.61 | 70.58 | 1.553 | 0.292 |
| hasMixed | `isset(array_slice($r['fields'], 0, 2)[0])` | 131.91 | 18.03 | 79.67 | 1.656 | 0.226 |
