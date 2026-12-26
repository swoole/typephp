# Floating point expressions inside foreach

Each timed call builds a PHP array of 64 positive doubles, then accumulates
one expression into a float over repeated passes. The loop variable has
mixed storage. Each case warms up for 500 batches. The checksum rounds the
final sum to thousandths. The [runtime test](../../tests/compiler/operator/float-batches.phpt)
also checks mixed inputs, ties, signed zeros, infinities and NaN.

## Reproduce

Set `BASELINE` to a checkout of `dd29bf1d`. Use the same optimized PHPX for
both compilers and apply the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/float-batches/workload.php -O2 --job 1 --build-dir build/flt-before -o flt-before
php bin/tpc.php benchmark/float-batches/workload.php -O2 --job 1 --build-dir build/flt-after -o flt-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./flt-before ./flt-after --workload float-batches --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. The runner rotates all three
engines over 15 rounds of 31,250 batches (two million values per case).
It checks every checksum and fails if any optimized median exceeds 1.30
times the Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are medians
in milliseconds. Ratios use unrounded times. Mixed arrays can take the
fallback path more often, so their timings may differ.

| Case | Expression added to `$sum` | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| total | `$v` | 17.56 | 13.57 | 12.76 | 1.376 | 1.064 |
| increase | `$v + 0.5` | 50.94 | 14.70 | 18.43 | 2.765 | 0.798 |
| discount | `$v - 1.25` | 56.68 | 14.79 | 16.85 | 3.364 | 0.878 |
| tax | `$v * 1.05` | 55.09 | 15.55 | 18.19 | 3.028 | 0.855 |
| scale | `$v * 100` | 37.10 | 15.49 | 16.48 | 2.251 | 0.940 |
| ratio | `$v / 100.0` | 58.56 | 15.83 | 29.48 | 1.986 | 0.537 |
| half | `$v / 2` | 60.63 | 14.99 | 29.81 | 2.034 | 0.503 |
| square | `$v * $v` | 63.65 | 15.33 | 16.36 | 3.890 | 0.937 |
| weighted | `$v * 1.5 + 0.25` | 69.86 | 15.98 | 21.55 | 3.242 | 0.742 |
| power | `$v ** 2` | 102.69 | 15.07 | 78.74 | 1.304 | 0.191 |
| pow | `pow($v, 2)` | 119.48 | 82.28 | 111.51 | 1.071 | 0.738 |
| neg | `-$v` | 60.78 | 17.99 | 17.29 | 3.516 | 1.041 |
| root | `sqrt($v)` | 59.39 | 20.43 | 39.18 | 1.516 | 0.521 |
| absolute | `abs($v)` | 46.88 | 26.59 | 36.27 | 1.292 | 0.733 |
| floor | `floor($v)` | 57.71 | 23.56 | 40.15 | 1.437 | 0.587 |
| ceil | `ceil($v)` | 58.94 | 21.33 | 38.64 | 1.525 | 0.552 |
| round | `round($v)` | 86.18 | 51.12 | 77.80 | 1.108 | 0.657 |
| cents | `round($v, 2)` | 90.00 | 52.79 | 82.57 | 1.090 | 0.639 |
| minimum | `min($v, 15.0)` | 82.73 | 28.84 | 50.13 | 1.650 | 0.575 |
| maximum | `max(5.0, $v)` | 79.70 | 25.85 | 48.71 | 1.636 | 0.531 |
| clamp | `min(20.0, max(5.0, $v))` | 143.70 | 24.89 | 70.23 | 2.046 | 0.354 |
| limit | `$v > 10.0 ? $v : 0.0` | 57.20 | 20.82 | 22.88 | 2.500 | 0.910 |
| finite | `(int)is_finite($v)` | 63.79 | 19.12 | 55.30 | 1.154 | 0.346 |
| log | `log($v)` | 71.11 | 28.46 | 49.83 | 1.427 | 0.571 |

All 24 cases passed the threshold. The simple sum is a control that already
used the float accumulator helper before this change. Small differences
in this case can reflect host load or generated code layout.
