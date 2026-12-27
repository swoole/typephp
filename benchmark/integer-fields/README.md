# Integer arithmetic and conditions on array fields

Each timed call builds 64 records with positive IDs, quantities and costs,
signed deltas, bit flags, masks and nullable integers. The first 40 cases
add an expression to a total. The last eight count records where the given
condition is true. Each case warms up for 500 batches before measurement.

The compiler checks the types of literal fields on a single row. It checks
intermediate sums, differences and products for overflow and shifts left
using unsigned bits. The optimized shifts accept literal counts from 0 to 31,
and remainder and integer division require positive literal divisors.
A failed check runs the original expression with its evaluation order intact.

The [runtime test](../../tests/compiler/operator/integer-fields.phpt)
covers negative values, signed boundaries, numeric strings, bitwise operations
on two strings, references, ArrayAccess, missing keys and exceptions.

## Reproduce

Set `BASELINE` to a checkout of `8d6b2359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/integer-fields/workload.php -O2 --job 1 --build-dir build/ints-before -o ints-before
php bin/tpc.php benchmark/integer-fields/workload.php -O2 --job 1 --build-dir build/ints-after -o ints-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./ints-before ./ints-after --workload integer-fields --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. The `total`, `price`,
`absolute` and `positive` cases exercise existing optimizations. Results
depend on field types, expression shape and host load.

Before the change, 36 of 48 cases exceeded the 1.30 threshold. All checksums
matched across the three engines. The highest optimized ratio was 1.186
for the `positive` case.

Four cases took longer than in the baseline binary. The median increased
from 27.47 to 29.88 ms for `total`, 26.46 to 35.01 ms for `price`, 38.99 to
48.45 ms for `absolute` and 55.17 to 61.95 ms for `positive`. These control
cases still passed the 1.30 threshold.

| Case | Expression or condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| total | `$row['qty']` | 27.47 | 29.88 | 37.88 | 0.725 | 0.789 |
| add | `$row['qty'] + 3` | 41.81 | 23.09 | 43.89 | 0.953 | 0.526 |
| minus | `$row['qty'] - 1` | 40.92 | 22.27 | 43.28 | 0.946 | 0.515 |
| scale | `$row['qty'] * 3` | 39.21 | 25.52 | 41.71 | 0.940 | 0.612 |
| price | `$row['qty'] * $row['cost']` | 26.46 | 35.01 | 57.01 | 0.464 | 0.614 |
| linear | `$row['qty'] * 3 + 1` | 65.14 | 26.47 | 48.20 | 1.352 | 0.549 |
| net | `($row['qty'] - 1) * $row['cost']` | 94.24 | 40.05 | 62.65 | 1.504 | 0.639 |
| neg | `-$row['delta']` | 51.05 | 26.44 | 43.37 | 1.177 | 0.610 |
| absolute | `abs($row['delta'])` | 38.99 | 48.45 | 51.53 | 0.757 | 0.940 |
| distance | `abs($row['qty'] - 12)` | 85.74 | 33.20 | 56.59 | 1.515 | 0.587 |
| minimum | `min($row['qty'], 10)` | 38.31 | 33.65 | 54.05 | 0.709 | 0.623 |
| stock | `max(0, $row['qty'] - 5)` | 122.79 | 35.17 | 57.97 | 2.118 | 0.607 |
| divide | `intdiv($row['qty'], 3)` | 95.60 | 28.94 | 74.01 | 1.292 | 0.391 |
| pages | `intdiv($row['qty'] + 9, 10)` | 124.74 | 31.67 | 75.77 | 1.646 | 0.418 |
| average | `intdiv($row['qty'] + $row['cost'], 2)` | 172.74 | 42.50 | 94.67 | 1.825 | 0.449 |
| mod | `$row['id'] % 7` | 89.78 | 40.69 | 61.54 | 1.459 | 0.661 |
| mask | `$row['flags'] & 15` | 80.19 | 28.80 | 41.05 | 1.954 | 0.702 |
| toggle | `$row['flags'] ^ 3` | 81.67 | 27.55 | 43.82 | 1.864 | 0.629 |
| set | `$row['flags'] \| 4` | 77.96 | 30.06 | 43.34 | 1.799 | 0.693 |
| shift | `$row['flags'] >> 2` | 84.53 | 29.01 | 46.46 | 1.819 | 0.624 |
| twice | `$row['qty'] << 1` | 79.28 | 27.90 | 46.33 | 1.711 | 0.602 |
| byte | `($row['flags'] >> 8) & 255` | 124.86 | 28.02 | 48.79 | 2.559 | 0.574 |
| bit | `(int)(($row['flags'] & 4) !== 0)` | 84.25 | 57.66 | 76.03 | 1.108 | 0.758 |
| all | `(int)(($row['flags'] & 3) === 3)` | 85.58 | 51.97 | 65.65 | 1.304 | 0.792 |
| odd | `(int)(($row['id'] % 2) === 1)` | 109.89 | 66.36 | 111.70 | 0.984 | 0.594 |
| enabled | `($row['flags'] & 1) ? 1 : 0` | 67.71 | 42.36 | 43.40 | 1.560 | 0.976 |
| optional | `($row['extra'] ?? 0) & 7` | 104.06 | 29.06 | 53.69 | 1.938 | 0.541 |
| pair | `$row['flags'] & $row['mask']` | 109.81 | 39.84 | 54.17 | 2.027 | 0.736 |
| packed | `($row['qty'] << 8) \| $row['cost']` | 146.74 | 36.36 | 61.32 | 2.393 | 0.593 |
| bucket | `($row['id'] - 1) % 10` | 118.68 | 42.06 | 66.26 | 1.791 | 0.635 |
| roundup | `($row['qty'] + 7) & ~7` | 107.63 | 28.00 | 44.43 | 2.422 | 0.630 |
| positive | `$row['delta'] > 0 ? $row['delta'] : 0` | 55.17 | 61.95 | 52.23 | 1.056 | 1.186 |
| tier | `intdiv($row['qty'] * $row['cost'], 10)` | 164.44 | 37.08 | 98.08 | 1.677 | 0.378 |
| discount | `max(0, $row['cost'] * $row['qty'] - 100)` | 184.44 | 71.31 | 80.29 | 2.297 | 0.888 |
| adjust | `abs($row['delta'] + 3)` | 114.88 | 38.77 | 59.99 | 1.915 | 0.646 |
| remain | `($row['extra'] ?? 0) + $row['qty'] * 2` | 157.11 | 40.70 | 70.86 | 2.217 | 0.574 |
| offset | `($row['id'] - 1) * 16` | 107.02 | 38.29 | 49.96 | 2.142 | 0.766 |
| modpair | `($row['qty'] + $row['cost']) % 10` | 143.86 | 37.47 | 79.07 | 1.819 | 0.474 |
| inverse | `$row['flags'] & ~3` | 77.61 | 29.16 | 40.47 | 1.918 | 0.720 |
| combine | `($row['flags'] & 255) \| ($row['mask'] << 8)` | 193.32 | 36.48 | 66.97 | 2.887 | 0.545 |
| active | `if ($row['flags'] & 1)` | 83.09 | 28.50 | 37.90 | 2.192 | 0.752 |
| none | `if (($row['flags'] & 12) === 0)` | 80.05 | 31.31 | 43.54 | 1.838 | 0.719 |
| any | `if (($row['flags'] & 5) !== 0)` | 85.01 | 27.65 | 47.40 | 1.793 | 0.583 |
| high | `if (($row['flags'] >> 8) > 127)` | 88.28 | 28.45 | 36.83 | 2.397 | 0.773 |
| cycle | `if ($row['id'] % 5 === 0)` | 97.36 | 39.51 | 70.90 | 1.373 | 0.557 |
| fallback | `if ((($row['extra'] ?? 0) & 2) !== 0)` | 98.12 | 29.99 | 58.81 | 1.669 | 0.510 |
| allowed | `if (($row['flags'] & $row['mask']) !== 0)` | 115.31 | 38.86 | 59.16 | 1.949 | 0.657 |
| group | `if (intdiv($row['id'] - 1, 8) === 2)` | 137.33 | 40.85 | 80.08 | 1.715 | 0.510 |
