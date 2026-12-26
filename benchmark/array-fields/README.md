# Lists and maps stored in array fields

Each timed call builds 64 records. Each record holds a three- or four-item
integer list, a map with an optional stock key, string tags and a nullable
list. The loop adds the result of one expression per record to a checksum.
The compiler sees a mixed foreach variable. Each case first warms up for
500 batches.

The [runtime test](../../tests/compiler/array/array-fields.phpt) covers
additional inputs including references, sparse arrays, numeric string keys,
missing fields and ArrayAccess reads. It checks that a search can return
key zero, a string key or false, and that integer overflow falls back to
the PHP reduction.

## Reproduce

Set `BASELINE` to a checkout of `a32cd1bd`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/array-fields/workload.php -O2 --job 1 --build-dir build/lists-before -o lists-before
php bin/tpc.php benchmark/array-fields/workload.php -O2 --job 1 --build-dir build/lists-after -o lists-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./lists-before ./lists-after --workload array-fields --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. The `count` and
`packed` cases use existing optimizations and serve as controls.
Results depend on collection sizes, element types and host load.

| Case | Expression added to `$sum` | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| count | `count($row['items'])` | 25.91 | 29.87 | 46.33 | 0.559 | 0.645 |
| sum | `array_sum($row['items'])` | 100.33 | 38.00 | 74.91 | 1.339 | 0.507 |
| product | `array_product($row['items'])` | 105.10 | 40.42 | 76.79 | 1.369 | 0.526 |
| max | `max($row['items'])` | 131.56 | 35.46 | 121.15 | 1.086 | 0.293 |
| min | `min($row['items'])` | 125.87 | 35.14 | 122.04 | 1.031 | 0.288 |
| filter | `count(array_filter($row['items']))` | 235.20 | 98.99 | 189.46 | 1.241 | 0.522 |
| values | `count(array_values($row['meta']))` | 142.59 | 27.93 | 114.43 | 1.246 | 0.244 |
| keys | `count(array_keys($row['meta']))` | 152.16 | 26.11 | 116.44 | 1.307 | 0.224 |
| slice | `count(array_slice($row['items'], 1, 2))` | 128.36 | 27.73 | 134.14 | 0.957 | 0.207 |
| member | `(int)in_array(3, $row['items'], true)` | 120.39 | 42.60 | 99.87 | 1.205 | 0.426 |
| search | `(int)(array_search(3, $row['items'], true) !== false)` | 164.72 | 85.74 | 110.06 | 1.497 | 0.779 |
| lookup | `(int)array_key_exists('stock', $row['meta'])` | 109.25 | 45.21 | 70.47 | 1.550 | 0.642 |
| packed | `(int)array_is_list($row['items'])` | 48.59 | 42.74 | 65.63 | 0.740 | 0.651 |
| first | `(int)(array_key_first($row['meta']) === 'qty')` | 122.59 | 76.46 | 83.63 | 1.466 | 0.914 |
| last | `(int)(array_key_last($row['meta']) === 'stock')` | 127.04 | 83.03 | 93.14 | 1.364 | 0.891 |
| firstkey | `(int)(array_key_first($row['items']) === 0)` | 113.88 | 71.38 | 84.45 | 1.349 | 0.845 |
| lastkey | `(int)array_key_last($row['items'])` | 102.49 | 57.71 | 69.26 | 1.480 | 0.833 |
| tags | `(int)in_array('sale', $row['tags'], true)` | 141.20 | 39.16 | 89.44 | 1.579 | 0.438 |
| match | `(int)in_array($row['id'], $row['items'], true)` | 180.68 | 75.59 | 108.17 | 1.670 | 0.699 |
| defaulted | `count($row['extra'] ?? [])` | 75.79 | 27.91 | 53.46 | 1.418 | 0.522 |
| optional | `array_sum($row['extra'] ?? [])` | 137.38 | 38.45 | 90.61 | 1.516 | 0.424 |
| mapped | `array_sum(array_map('abs', $row['items']))` | 547.62 | 54.98 | 418.86 | 1.307 | 0.131 |
| union | `count($row['meta'] + ['stock' => 0])` | 260.77 | 36.70 | 142.34 | 1.832 | 0.258 |
| merge | `count(array_merge($row['meta'], ['qty' => 0]))` | 197.56 | 37.00 | 161.08 | 1.226 | 0.230 |

Before optimization, 15 cases exceeded the threshold. All 24 optimized
medians fell below the corresponding Zend medians. The largest drop was
in the sum of absolute values. The compiler can process integer elements
in one pass without creating a mapped array. Other element types and
integer overflow use the original PHP operations.
