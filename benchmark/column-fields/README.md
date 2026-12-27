# Integer columns in array records

Each call builds 64 rows with numeric columns for identifiers, quantities,
prices, flags, strings and nested arrays. The first 40 loops add values to
a total. The last eight count rows matching a condition. Each case warms up
for 500 batches before timing starts.

Literal integers and nonnumeric string keys can share the same fast path
for up to four array offsets on a mixed local. The compiler preserves the
key type when an offset calls `ArrayAccess`. String consumers take a snapshot
of the selected value when the operation can call PHP. Byte reads check the
string and offset before accessing memory.

For `strlen(explode($sep, $row[6])[1] ?? '')`, a nonempty literal separator
lets the compiler scan for the requested token without building an array.
The scan skips whole separators. It preserves empty tokens and counts the
remaining bytes when the requested token is the last one allowed by a
positive limit. A missing token uses the byte length of the literal default.

The [runtime test](../../tests/compiler/array/column-fields.phpt) checks
packed and sparse rows, references, overloaded offsets, nulls, overflow,
binary strings, strict types and split limits. The [code generation test](../../phpunit/src/ColumnFieldTest.php)
checks that dynamic columns, expressions spanning different rows and
unguarded reads of a potentially missing token keep their ordinary behavior.

## Reproduce

Set `BASELINE` to a checkout of `b78ba03c`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/column-fields/workload.php -O2 --job 1 --build-dir build/column-before -o column-before
php bin/tpc.php benchmark/column-fields/workload.php -O2 --job 1 --build-dir build/column-after -o column-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./column-before ./column-after --workload column-fields --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 34 of 48 cases exceeded the 1.30 threshold. All checksums
matched across the three engines. The highest optimized ratio was 0.987
for the `last` case.

Four medians increased relative to the previous binary. The increases
were 1.4% for `id`, 5.7% for `discount`, 6.2% for `column` and 8.6% for
`equal`. All four remained faster than Zend in this run.

| Case | Expression or condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| id | `$row[0]` | 20.04 | 20.32 | 30.54 | 0.656 | 0.665 |
| total | `$row[1] * $row[2] + $row[0]` | 76.38 | 31.03 | 52.51 | 1.455 | 0.591 |
| delta | `abs($row[1] - $row[2])` | 89.10 | 34.07 | 51.29 | 1.737 | 0.664 |
| bound | `min(255, max(0, $row[2] - 20))` | 124.73 | 24.58 | 67.72 | 1.842 | 0.363 |
| divide | `intdiv($row[2] + 99, 100)` | 90.36 | 24.26 | 64.41 | 1.403 | 0.377 |
| bits | `$row[3] & 15` | 41.08 | 18.99 | 33.93 | 1.211 | 0.560 |
| shift | `($row[3] >> 4) & 255` | 77.30 | 21.27 | 39.07 | 1.978 | 0.544 |
| low | `$row[3] % 32` | 51.42 | 22.15 | 49.66 | 1.035 | 0.446 |
| discount | `($row[4] ?? 1) * $row[1]` | 25.80 | 27.26 | 48.64 | 0.530 | 0.560 |
| amount | `(int)round($row[5] * $row[1], 2)` | 138.88 | 64.46 | 122.22 | 1.136 | 0.527 |
| length | `strlen($row[6])` | 24.17 | 22.31 | 33.00 | 0.733 | 0.676 |
| trimmed | `strlen(trim($row[6]))` | 107.35 | 43.67 | 51.18 | 2.097 | 0.853 |
| part | `strlen(substr($row[6], 1, 3))` | 146.72 | 41.02 | 83.77 | 1.751 | 0.490 |
| char | `ord($row[6][0])` | 92.08 | 21.28 | 56.96 | 1.616 | 0.374 |
| prefix | `(int)str_starts_with($row[6], 'sku')` | 112.64 | 55.80 | 66.81 | 1.686 | 0.835 |
| contains | `(int)str_contains($row[6], '42')` | 107.64 | 60.33 | 76.76 | 1.402 | 0.786 |
| end | `(int)str_ends_with($row[6], '0')` | 95.66 | 55.74 | 68.99 | 1.387 | 0.808 |
| cmp | `(int)(strcasecmp($row[6], 'SKU-42') === 0)` | 110.48 | 32.50 | 76.64 | 1.442 | 0.424 |
| search | `strcspn($row[6], '-')` | 104.53 | 53.51 | 64.53 | 1.620 | 0.829 |
| split | `count(explode('-', $row[6]))` | 252.61 | 55.29 | 181.06 | 1.395 | 0.305 |
| token | `strlen(explode('-', $row[6])[1] ?? '')` | 384.33 | 74.86 | 214.51 | 1.792 | 0.349 |
| clean | `strlen(str_replace('-', '', $row[6]))` | 267.57 | 64.35 | 143.65 | 1.863 | 0.448 |
| optional | `strlen(trim($row[7] ?? ''))` | 42.37 | 40.96 | 86.51 | 0.490 | 0.473 |
| fallback | `(int)str_contains($row[7] ?? '', 'ab')` | 63.39 | 54.11 | 97.95 | 0.647 | 0.552 |
| count | `count($row[8])` | 22.11 | 21.64 | 33.23 | 0.666 | 0.651 |
| sum | `array_sum($row[8])` | 96.06 | 34.80 | 65.90 | 1.458 | 0.528 |
| product | `array_product($row[8])` | 95.49 | 34.67 | 66.06 | 1.446 | 0.525 |
| highest | `max($row[8])` | 137.65 | 38.36 | 98.33 | 1.400 | 0.390 |
| keys | `count(array_keys($row[8]))` | 159.01 | 19.16 | 98.96 | 1.607 | 0.194 |
| slice | `count(array_slice($row[8], 1, 2))` | 175.84 | 18.45 | 113.08 | 1.555 | 0.163 |
| filter | `count(array_filter($row[8]))` | 221.31 | 80.91 | 158.00 | 1.401 | 0.512 |
| member | `(int)in_array(2, $row[8], true)` | 119.33 | 29.27 | 84.20 | 1.417 | 0.348 |
| key | `(int)array_key_exists('tag', $row[9])` | 98.89 | 30.54 | 57.33 | 1.725 | 0.533 |
| first | `array_key_first($row[8])` | 80.83 | 46.34 | 47.47 | 1.703 | 0.976 |
| last | `array_key_last($row[8])` | 84.92 | 48.84 | 49.48 | 1.716 | 0.987 |
| pair | `abs($row[8][0] - $row[8][1])` | 150.45 | 44.61 | 77.53 | 1.941 | 0.575 |
| label | `strlen($row[9]['label'])` | 116.42 | 29.05 | 52.46 | 2.219 | 0.554 |
| line | `$row[9]['lines'][0]['qty'] & 7` | 159.65 | 55.75 | 100.01 | 1.596 | 0.557 |
| path | `array_sum($row[9]['lines'][0]['values'])` | 203.36 | 86.99 | 138.06 | 1.473 | 0.630 |
| column | `strlen($row[9]['lines'][0]['name'] ?? '')` | 62.72 | 66.60 | 132.54 | 0.473 | 0.503 |
| active | `if ($row[3] & 1)` | 64.60 | 18.69 | 28.18 | 2.292 | 0.663 |
| isSet | `if (isset($row[7]))` | 20.85 | 19.03 | 21.60 | 0.965 | 0.881 |
| flag | `if (($row[3] & 16) !== 0)` | 66.46 | 24.53 | 34.42 | 1.931 | 0.713 |
| large | `if (($row[3] >> 4) > 127)` | 74.89 | 21.24 | 28.84 | 2.596 | 0.736 |
| valid | `if (($row[4] ?? 0) > 2)` | 25.35 | 25.26 | 34.99 | 0.725 | 0.722 |
| index | `if ($row[8][0] % 2 === 0)` | 94.29 | 24.16 | 71.41 | 1.320 | 0.338 |
| equal | `if ($row[6] === 'sku-42')` | 29.84 | 32.42 | 35.89 | 0.831 | 0.903 |
| match | `if ($row[6][0] === 's')` | 49.79 | 21.78 | 49.02 | 1.016 | 0.444 |
