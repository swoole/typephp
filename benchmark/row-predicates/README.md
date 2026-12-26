# Conditions in foreach loops

Each case counts rows that match a condition. The 64 input rows contain
integer quantities, strings, boolean flags, nullable discounts and nested
arrays. A timed call builds the rows once, traverses them and returns the
number of matches. Each case warms up for 500 batches first.

## Reproduce

Set `BASELINE` to a checkout of `3af10759` and use the same optimized PHPX
for both compilers. Apply the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-predicates/workload.php -O2 --job 1 --build-dir build/pred-before -o pred-before
php bin/tpc.php benchmark/row-predicates/workload.php -O2 --job 1 --build-dir build/pred-after -o pred-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./pred-before ./pred-after --workload row-predicates --rounds 15
```

Select an available CPU or omit `taskset`. This command rotates the three
engines over 15 rounds of 15,625 batches per case (one million rows).
The runner checks all 24 counts every round and fails if any optimized
median exceeds 1.30 times the Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. The table shows
median elapsed times in milliseconds and ratios computed before rounding.
Results depend on input types, match frequency and host load.

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| flag | `$row['active']` | 16.30 | 19.16 | 16.40 | 0.993 | 1.168 |
| present | `isset($row['discount'])` | 15.32 | 11.78 | 14.34 | 1.068 | 0.822 |
| filled | `!empty($row['discount'])` | 17.90 | 14.55 | 16.68 | 1.073 | 0.872 |
| exists | `array_key_exists('discount', $row)` | 17.28 | 14.73 | 18.96 | 0.911 | 0.777 |
| isnull | `$row['discount'] === null` | 17.05 | 15.04 | 19.55 | 0.872 | 0.769 |
| typed | `is_int($row['discount'])` | 17.04 | 16.21 | 19.54 | 0.872 | 0.830 |
| same | `$row['kind'] === 'red'` | 20.84 | 18.74 | 22.70 | 0.918 | 0.825 |
| diff | `$row['kind'] !== 'blue'` | 23.84 | 19.17 | 24.82 | 0.961 | 0.772 |
| loose | `$row['kind'] == 'red'` | 22.96 | 22.01 | 20.58 | 1.116 | 1.069 |
| status | `$row['status'] === 1` | 12.98 | 15.15 | 22.15 | 0.586 | 0.684 |
| limit | `$row['qty'] > 4` | 21.78 | 21.03 | 18.94 | 1.150 | 1.110 |
| pair | `$row['qty'] >= $row['price']` | 39.37 | 22.25 | 25.66 | 1.535 | 0.867 |
| both | `$row['active'] && $row['qty'] > 4` | 30.06 | 29.92 | 24.06 | 1.249 | 1.244 |
| either | `$row['kind'] === 'red' \|\| $row['kind'] === 'blue'` | 41.52 | 35.07 | 35.39 | 1.173 | 0.991 |
| range | `$row['qty'] >= 2 && $row['qty'] < 8` | 33.37 | 33.73 | 27.72 | 1.204 | 1.217 |
| optional | `isset($row['discount']) && $row['discount'] > 1` | 20.89 | 18.45 | 17.09 | 1.222 | 1.080 |
| defaulted | `($row['discount'] ?? 0) > 1` | 37.41 | 15.09 | 21.85 | 1.712 | 0.690 |
| member | `in_array($row['kind'], ['red', 'blue'], true)` | 48.40 | 19.18 | 23.60 | 2.051 | 0.813 |
| codes | `in_array($row['status'], [1, 3, 5], true)` | 50.17 | 17.80 | 21.48 | 2.336 | 0.829 |
| lookup | `isset($allowed[$row['kind']])` | 38.68 | 31.52 | 27.81 | 1.391 | 1.133 |
| prefix | `str_starts_with($row['name'], 'item1')` | 40.35 | 33.39 | 41.30 | 0.977 | 0.808 |
| length | `strlen($row['name']) > 5` | 17.61 | 16.87 | 24.92 | 0.707 | 0.677 |
| nested | `isset($row['meta']['id'])` | 20.27 | 18.24 | 31.95 | 0.635 | 0.571 |
| child | `($row['meta']['id'] ?? 0) > 32` | 53.59 | 20.37 | 36.33 | 1.475 | 0.561 |

The [array hot paths](../array-hotpaths/README.md) workload also exercises
strict string comparisons with the first and last keys. In a separate
15-round run with the same compiler versions, `array_key_first($row) === 'id'`
went from 39.44 to 20.91 ms (Zend 33.76 ms), and
`array_key_last($row) === 'name'` went from 43.66 to 19.72 ms (Zend 39.08 ms).
