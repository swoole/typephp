# Nested fields in array records

Each call builds 64 records with quantities, prices, flags, a small list,
a map and a profile. The first 40 cases add the result to a running total.
The last eight count the records that match a condition. Each case warms
up for 500 batches before timing starts.

In loops, the compiler can probe up to four literal string keys on the
same mixed local. The probe reads array buckets without calling user code.
It uses the original operation if it encounters an overloaded offset, a
type mismatch or arithmetic overflow. A missing or null field can select
an explicit default. Optional string consumers fetch the selected value
once, including when an intermediate receiver implements `ArrayAccess`.

The [runtime test](../../tests/compiler/array/nested-fields.phpt) checks
callback order, references, missing keys, nulls, integer overflow and
strict type errors. The [code generation test](../../phpunit/src/NestedFieldTest.php)
checks the fast paths and excludes dynamic keys, numeric string keys and
operands from different rows from the shared probe.

## Reproduce

Set `BASELINE` to a checkout of `0e986ec3`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/nested-fields/workload.php -O2 --job 1 --build-dir build/nested-before -o nested-before
php bin/tpc.php benchmark/nested-fields/workload.php -O2 --job 1 --build-dir build/nested-after -o nested-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./nested-before ./nested-after --workload nested-fields --rounds 15 --iterations 31250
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

Before the change, 25 of 48 cases exceeded the 1.30 threshold. All checksums
matched across the three engines. The highest optimized ratio was 1.020
for the `status` case.

Four cases took longer than in the baseline binary. Median time rose by
1.9% for `cost`, 5.3% for `checked`, 0.7% for `has` and 8.5% for `status`.
All four remained within the 1.30 limit.

| Case | Expression or condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| quantity | `$row['stats']['qty']` | 63.67 | 63.48 | 66.54 | 0.957 | 0.954 |
| increment | `$row['stats']['qty'] + 1` | 70.30 | 49.30 | 74.32 | 0.946 | 0.663 |
| cost | `$row['stats']['qty'] * $row['stats']['cost']` | 75.61 | 77.07 | 119.27 | 0.634 | 0.646 |
| weighted | `$row['stats']['qty'] * $row['stats']['cost'] + 1` | 136.89 | 78.46 | 128.66 | 1.064 | 0.610 |
| divide | `intdiv($row['stats']['qty'], 4)` | 119.98 | 51.08 | 112.00 | 1.071 | 0.456 |
| pages | `intdiv($row['stats']['qty'] + 9, 10)` | 136.58 | 53.88 | 114.81 | 1.190 | 0.469 |
| abs | `abs($row['stats']['qty'] - $row['stats']['cost'])` | 187.20 | 88.67 | 129.92 | 1.441 | 0.682 |
| min | `min(10, $row['stats']['qty'])` | 130.94 | 55.30 | 93.23 | 1.404 | 0.593 |
| limit | `max(0, $row['stats']['qty'] - 3)` | 163.38 | 61.08 | 96.12 | 1.700 | 0.635 |
| mask | `$row['stats']['flags'] & 7` | 114.56 | 40.41 | 73.34 | 1.562 | 0.551 |
| byte | `($row['stats']['flags'] >> 8) & 255` | 163.77 | 36.72 | 74.95 | 2.185 | 0.490 |
| mod | `$row['stats']['qty'] % 3` | 117.57 | 74.53 | 95.24 | 1.234 | 0.783 |
| optional | `$row['stats']['extra'] ?? 0` | 81.18 | 41.25 | 77.61 | 1.046 | 0.532 |
| gift | `($row['stats']['extra'] ?? 0) * 2` | 138.15 | 45.50 | 82.86 | 1.667 | 0.549 |
| bit | `(int)(($row['stats']['flags'] & 8) !== 0)` | 115.71 | 67.12 | 106.66 | 1.085 | 0.629 |
| amount | `(int)round($row['stats']['price'] * $row['stats']['qty'], 2)` | 280.72 | 129.69 | 201.32 | 1.394 | 0.644 |
| count | `count($row['stats']['values'])` | 72.35 | 45.25 | 70.77 | 1.022 | 0.639 |
| values | `count(array_values($row['stats']['values']))` | 165.34 | 46.56 | 87.98 | 1.879 | 0.529 |
| keys | `count(array_keys($row['stats']['values']))` | 220.03 | 44.87 | 147.47 | 1.492 | 0.304 |
| sum | `array_sum($row['stats']['values'])` | 152.63 | 67.59 | 109.12 | 1.399 | 0.619 |
| product | `array_product($row['stats']['values'])` | 160.81 | 69.68 | 106.35 | 1.512 | 0.655 |
| maximum | `max($row['stats']['values'])` | 209.15 | 68.69 | 153.70 | 1.361 | 0.447 |
| minimum | `min($row['stats']['values'])` | 184.75 | 67.93 | 147.66 | 1.251 | 0.460 |
| member | `(int)in_array(3, $row['stats']['values'], true)` | 163.06 | 80.63 | 140.41 | 1.161 | 0.574 |
| found | `(int)(array_search(3, $row['stats']['values'], true) !== false)` | 185.11 | 120.59 | 147.00 | 1.259 | 0.820 |
| key | `(int)array_key_exists('a', $row['stats']['map'])` | 147.69 | 59.33 | 88.97 | 1.660 | 0.667 |
| first | `array_key_first($row['stats']['values'])` | 126.05 | 80.09 | 84.90 | 1.485 | 0.943 |
| last | `array_key_last($row['stats']['values'])` | 139.34 | 85.15 | 100.91 | 1.381 | 0.844 |
| length | `strlen($row['profile']['name'])` | 131.27 | 46.74 | 72.58 | 1.809 | 0.644 |
| equal | `(int)(strcmp($row['profile']['name'], 'item-1') === 0)` | 155.99 | 71.86 | 136.86 | 1.140 | 0.525 |
| prefix | `(int)str_starts_with($row['profile']['name'], 'item')` | 157.45 | 101.39 | 104.33 | 1.509 | 0.972 |
| seek | `strcspn($row['profile']['name'], '-')` | 166.84 | 102.87 | 115.20 | 1.448 | 0.893 |
| split | `count(explode('-', $row['profile']['name']))` | 316.11 | 87.56 | 252.17 | 1.254 | 0.347 |
| token | `strlen(explode('-', $row['profile']['name'])[0])` | 394.18 | 66.37 | 278.44 | 1.416 | 0.238 |
| replace | `strlen(str_replace('-', '', $row['profile']['name']))` | 347.05 | 90.43 | 239.82 | 1.447 | 0.377 |
| trim | `strlen(trim($row['profile']['name'], '0..9'))` | 262.55 | 74.02 | 219.21 | 1.198 | 0.338 |
| fallback | `strlen(trim($row['profile']['nick'] ?? ''))` | 196.61 | 108.09 | 138.73 | 1.417 | 0.779 |
| code | `(int)str_contains($row['profile']['nick'] ?? '', 'ab')` | 173.28 | 119.52 | 169.25 | 1.024 | 0.706 |
| meta | `count($row['meta']['stats']['values'])` | 127.17 | 63.98 | 118.41 | 1.074 | 0.540 |
| deep | `array_sum($row['meta']['stats']['values'])` | 206.04 | 91.32 | 150.42 | 1.370 | 0.607 |
| positive | `if ($row['stats']['qty'] > 5)` | 71.68 | 70.61 | 70.41 | 1.018 | 1.003 |
| active | `if ($row['stats']['flags'] & 1)` | 102.89 | 46.28 | 67.20 | 1.531 | 0.689 |
| range | `if (($row['stats']['flags'] >> 8) > 127)` | 120.45 | 45.00 | 74.32 | 1.621 | 0.606 |
| checked | `if (($row['stats']['extra'] ?? 0) > 1)` | 44.69 | 47.05 | 70.93 | 0.630 | 0.663 |
| stock | `if ($row['stats']['qty'] >= $row['stats']['cost'])` | 85.92 | 85.70 | 111.37 | 0.771 | 0.769 |
| match | `if ($row['meta']['stats']['qty'] % 2 === 0)` | 189.49 | 85.86 | 134.29 | 1.411 | 0.639 |
| has | `if (isset($row['profile']['nick']))` | 43.89 | 44.20 | 53.73 | 0.817 | 0.823 |
| status | `if ($row['profile']['status'] === 'ok')` | 59.79 | 64.89 | 63.62 | 0.940 | 1.020 |
