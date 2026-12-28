# First and last array entries in foreach loops

These 40 cases use PHP 8.5 or newer. Eight append values or keys to a
result array. Sixteen read a value with `array_first` or `array_last`
and a default. Ten index an array by its own first or last key, and six
compare an entry or key to a literal. Each batch contains 64 rows with
lists, sparse and mixed keys, nested paths, and optional fields. The
indexed cases use nonempty arrays to avoid timing deprecation messages
for null offsets. The runtime test covers that behavior separately.

For a stable local or a literal path, the compiler reads a live bucket
without advancing the internal PHP cursor. A reversal swaps the requested
end. Reindexing preserves value order. Strict key searches stop at the
first matching entry in the selected direction. For slices, the compiler
uses the normalized bounds to index a packed list without holes or skip
live entries in a sparse table.

For integer sums with an integer default, the compiler checks the selected
entry and the addition for overflow before updating the accumulator.
A failed check leaves the expression available for ordinary evaluation.

The compiler copies the selected value before releasing earlier results.
An append can consume this owned snapshot directly.
When the lookup repeats the source path, a single guarded read can serve
both the key selection and the final lookup. On an empty array or a failed
guard, Zend evaluates the offset with the appropriate read mode. This
preserves the PHP 8.5 null-offset diagnostic and ArrayAccess call order.

The [runtime test](../../tests/compiler/operator/row-boundaries.phpt)
compares dynamic and direct calls. It also checks reference snapshots,
cursor position, defaults with side effects, warnings and invalid inputs.
The [compiler test](../../phpunit/src/RowBoundaryTest.php) checks generated
code for stable sources, different paths, dynamic offsets and loose filters.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-boundaries/workload.php -O2 --job 1 --build-dir build/rowbound-before -o rowbound-before
php bin/tpc.php benchmark/row-boundaries/workload.php -O2 --job 1 --build-dir build/rowbound-after -o rowbound-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./rowbound-before ./rowbound-after --workload row-boundaries --rounds 15 --iterations 15625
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
ldd ./rowbound-before ./rowbound-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 35 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.873 for
`hasFirst`. The geometric mean of the time ratios changed from 1.702 to 0.531.

The highest of the 600 same-round ratios was 1.053. Two earlier
15-round runs illustrate why individual samples were also checked.
Before the integer accumulation change, nine samples exceeded 1.30,
with a maximum of 1.850. After that change, one `copyFirst` sample
reached 1.414. The table covers the final run with direct appends.

A separate five-round screen using 1,536 batches and the compiler
immediately before this change found 38 cases above 1.30, with a
maximum of 2.249. All 78 earlier workloads produced byte-identical
main C++ files before and after this change.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| copyFirst | `array_first($r['fields'])` | 42.55 | 25.52 | 34.49 | 1.234 | 0.740 |
| copyLast | `array_last($r['fields'])` | 44.14 | 29.27 | 33.99 | 1.299 | 0.861 |
| copyStart | `array_key_first($r['extra'] ?? [])` | 54.03 | 28.55 | 40.75 | 1.326 | 0.701 |
| copyEnd | `array_key_last($r['extra'] ?? [])` | 56.20 | 30.92 | 43.30 | 1.298 | 0.714 |
| copyFirstKey | `array_first(array_keys($r['fields']))` | 108.00 | 33.84 | 70.48 | 1.532 | 0.480 |
| copyLastKey | `array_last(array_keys($r['fields']))` | 107.92 | 36.38 | 70.60 | 1.529 | 0.515 |
| copyMatch | `array_first(array_keys($r['fields'], 1, true))` | 129.70 | 34.09 | 74.56 | 1.739 | 0.457 |
| copyLastMatch | `array_last(array_keys($r['fields'], null, true))` | 117.22 | 34.36 | 63.87 | 1.835 | 0.538 |
| headList | `array_first($r['items']) ?? 0` | 55.31 | 13.33 | 28.62 | 1.932 | 0.466 |
| tailList | `array_last($r['items']) ?? 0` | 58.31 | 15.25 | 28.68 | 2.033 | 0.532 |
| headMixed | `array_first($r['fields']) ?? 0` | 60.33 | 21.29 | 32.34 | 1.865 | 0.658 |
| tailMixed | `array_last($r['fields']) ?? 0` | 60.75 | 21.13 | 33.64 | 1.806 | 0.628 |
| headNested | `array_first($r['meta']['fields']) ?? 0` | 74.71 | 20.32 | 39.55 | 1.889 | 0.514 |
| tailNested | `array_last($r['meta']['fields']) ?? 0` | 75.81 | 22.41 | 39.72 | 1.908 | 0.564 |
| headOptional | `array_first($r['extra'] ?? []) ?? 0` | 72.12 | 15.78 | 36.38 | 1.982 | 0.434 |
| tailOptional | `array_last($r['extra'] ?? []) ?? 0` | 72.15 | 16.45 | 37.03 | 1.948 | 0.444 |
| headValue | `array_first(array_values($r['fields'])) ?? 0` | 114.24 | 35.62 | 59.74 | 1.912 | 0.596 |
| tailValue | `array_last(array_values($r['fields'])) ?? 0` | 117.16 | 36.17 | 60.59 | 1.934 | 0.597 |
| headReverse | `array_first(array_reverse($r['fields'])) ?? 0` | 166.32 | 38.69 | 77.57 | 2.144 | 0.499 |
| tailReverse | `array_last(array_reverse($r['items'], true)) ?? 0` | 173.31 | 28.74 | 106.42 | 1.629 | 0.270 |
| headSlice | `array_first(array_slice($r['items'], 1, 3)) ?? 0` | 102.95 | 35.32 | 67.63 | 1.522 | 0.522 |
| tailSlice | `array_last(array_slice($r['items'], 0, -1)) ?? 0` | 104.48 | 37.70 | 68.95 | 1.515 | 0.547 |
| headSparse | `array_first(array_slice($r['fields'], -2, null, true)) ?? 0` | 160.78 | 41.04 | 87.72 | 1.833 | 0.468 |
| tailSparse | `array_last(array_slice($r['fields'], 0, 2)) ?? 0` | 177.57 | 38.81 | 82.39 | 2.155 | 0.471 |
| headByKey | `$r['items'][array_key_first($r['items'])] ?? 0` | 97.73 | 27.14 | 44.42 | 2.200 | 0.611 |
| tailByKey | `$r['items'][array_key_last($r['items'])] ?? 0` | 98.60 | 29.44 | 48.05 | 2.052 | 0.613 |
| headField | `$r['fields'][array_key_first($r['fields'])] ?? 0` | 112.60 | 33.35 | 53.79 | 2.094 | 0.620 |
| tailField | `$r['fields'][array_key_last($r['fields'])] ?? 0` | 114.18 | 34.85 | 56.20 | 2.032 | 0.620 |
| headPath | `$r['meta']['fields'][array_key_first($r['meta']['fields'])] ?? 0` | 149.05 | 37.74 | 73.53 | 2.027 | 0.513 |
| tailPath | `$r['meta']['fields'][array_key_last($r['meta']['fields'])] ?? 0` | 144.61 | 39.79 | 75.43 | 1.917 | 0.527 |
| hasHead | `isset($r['fields'][array_key_first($r['fields'])])` | 101.50 | 17.80 | 58.46 | 1.736 | 0.304 |
| hasTail | `isset($r['fields'][array_key_last($r['fields'])])` | 101.23 | 18.51 | 58.31 | 1.736 | 0.317 |
| hasHeadList | `isset($r['items'][array_key_first($r['items'])])` | 85.61 | 13.25 | 46.03 | 1.860 | 0.288 |
| hasTailList | `isset($r['items'][array_key_last($r['items'])])` | 88.61 | 13.65 | 48.78 | 1.816 | 0.280 |
| hasFirst | `(array_first($r['fields']) !== null)` | 48.04 | 30.51 | 34.96 | 1.374 | 0.873 |
| hasLast | `(array_last($r['items']) === 2)` | 44.76 | 22.65 | 38.61 | 1.159 | 0.587 |
| hasDefault | `(array_last($r['extra'] ?? []) === null)` | 55.75 | 27.87 | 39.84 | 1.399 | 0.700 |
| hasFirstKey | `(array_key_first($r['extra'] ?? []) === 'id')` | 60.41 | 27.47 | 44.51 | 1.357 | 0.617 |
| hasLastKey | `(array_key_last($r['extra'] ?? []) === null)` | 61.81 | 30.17 | 43.31 | 1.427 | 0.697 |
| hasNested | `(array_first($r['meta']['fields']) === 1)` | 56.28 | 30.72 | 47.54 | 1.184 | 0.646 |
