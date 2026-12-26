# Floating point calculations on array fields

Each timed call builds 64 records with a double price, integer quantity,
double fee and nullable discount. Each loop adds one expression per record
to a floating point total. The checksum rounds the total multiplied by
1,000 to an integer. Each case warms up for 500 batches.

The compiler probes literal keys on a single row and checks numeric types
before using native arithmetic. A product retains its own rounding step.
Pure integer pairs, zero divisors, numeric strings and ArrayAccess reads
use the original expression. The [runtime test](../../tests/compiler/operator/price-fields.phpt)
also covers references, missing discounts, signed zero, non-finite values,
rounding modes and differences between integers above 2^53.

## Reproduce

Set `BASELINE` to a checkout of `8a124f63`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/price-fields/workload.php -O2 --job 1 --build-dir build/prices-before -o prices-before
php bin/tpc.php benchmark/price-fields/workload.php -O2 --job 1 --build-dir build/prices-after -o prices-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./prices-before ./prices-after --workload price-fields --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. The `total` case uses
an existing single-field optimization as a control. Results depend
on field types, expression shape and host load.

Before the change, 25 of 32 cases exceeded the 1.30 threshold. After the
change, the highest ratio was 0.882 for the control and 0.865 for the
mixed double and integer difference inside `abs`.

| Case | Expression added to `$sum` | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| total | `$row['price']` | 32.47 | 33.45 | 37.91 | 0.856 | 0.882 |
| pair | `$row['price'] + $row['fee']` | 72.36 | 40.16 | 57.48 | 1.259 | 0.699 |
| delta | `$row['price'] - $row['fee']` | 77.48 | 41.22 | 56.13 | 1.380 | 0.734 |
| price | `$row['price'] * $row['qty']` | 62.30 | 41.44 | 57.66 | 1.080 | 0.719 |
| weighted | `$row['price'] * $row['qty'] + $row['fee']` | 120.42 | 54.07 | 80.83 | 1.490 | 0.669 |
| net | `($row['price'] - $row['fee']) * $row['qty']` | 132.15 | 54.78 | 79.09 | 1.671 | 0.693 |
| tax | `$row['price'] * 1.05` | 51.91 | 24.01 | 45.22 | 1.148 | 0.531 |
| scale | `$row['price'] * 100` | 40.88 | 22.88 | 45.79 | 0.893 | 0.500 |
| rate | `$row['price'] / 100.0` | 61.75 | 23.34 | 53.43 | 1.156 | 0.437 |
| avg | `($row['price'] + $row['fee']) / 2` | 130.88 | 42.62 | 72.84 | 1.797 | 0.585 |
| negative | `-$row['price']` | 53.22 | 22.30 | 46.35 | 1.148 | 0.481 |
| absolute | `abs($row['price'] - $row['fee'])` | 157.64 | 55.36 | 74.73 | 2.109 | 0.741 |
| square | `$row['price'] * $row['price']` | 105.87 | 27.02 | 58.10 | 1.822 | 0.465 |
| power | `$row['price'] ** 2` | 134.04 | 27.71 | 100.98 | 1.327 | 0.274 |
| cents | `round($row['price'], 2)` | 123.49 | 60.29 | 89.16 | 1.385 | 0.676 |
| rounded | `round($row['price'] * $row['qty'], 2)` | 196.13 | 81.67 | 119.45 | 1.642 | 0.684 |
| floor | `floor($row['price'])` | 86.87 | 30.97 | 53.90 | 1.612 | 0.574 |
| ceil | `ceil($row['price'])` | 84.06 | 30.66 | 57.01 | 1.474 | 0.538 |
| min | `min(15.0, $row['price'])` | 89.81 | 35.57 | 56.38 | 1.593 | 0.631 |
| max | `max($row['price'], 5.0)` | 86.28 | 36.78 | 58.85 | 1.466 | 0.625 |
| clamp | `min(20.0, max(5.0, $row['price']))` | 140.40 | 41.64 | 75.38 | 1.862 | 0.552 |
| limit | `$row['price'] > 10.0 ? $row['price'] : 0.0` | 80.07 | 26.96 | 56.47 | 1.418 | 0.477 |
| root | `sqrt($row['price'])` | 82.64 | 29.24 | 52.89 | 1.563 | 0.553 |
| optional | `$row['discount'] ?? 0.0` | 73.96 | 27.57 | 48.79 | 1.516 | 0.565 |
| reverse | `$row['qty'] * $row['price']` | 108.82 | 37.97 | 55.56 | 1.958 | 0.683 |
| unit | `$row['price'] / $row['qty']` | 109.72 | 38.19 | 66.36 | 1.653 | 0.576 |
| distance | `abs($row['price'] - $row['qty'])` | 151.10 | 60.83 | 70.30 | 2.149 | 0.865 |
| balance | `max(0.0, $row['price'] - $row['fee'])` | 165.50 | 52.75 | 75.67 | 2.187 | 0.697 |
| invoice | `round($row['price'] * $row['qty'] + $row['fee'], 2)` | 278.61 | 114.87 | 143.44 | 1.942 | 0.801 |
| factor | `$row['price'] * (1.0 + $row['fee'])` | 142.41 | 40.80 | 61.68 | 2.309 | 0.661 |
| discount | `$row['price'] * $row['qty'] - ($row['discount'] ?? 0.0)` | 212.82 | 57.65 | 97.05 | 2.193 | 0.594 |
| subtotal | `($row['price'] + $row['fee']) / $row['qty']` | 189.64 | 54.24 | 87.68 | 2.163 | 0.619 |
