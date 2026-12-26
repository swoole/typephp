# Numeric expressions inside foreach

Each case accumulates one expression over a plain PHP array of 64 signed
integers. The timed call builds the array once and traverses it repeatedly.
Each case warms up for 500 batches first. The compiler sees a mixed loop
variable. The runtime tests also exercise non-integers and integer limits.

## Reproduce

Set `BASELINE` to a checkout of `b3745bec`. Use the same optimized PHPX for
both compilers and apply the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/numeric-batches/workload.php -O2 --job 1 --build-dir build/num-before -o num-before
php bin/tpc.php benchmark/numeric-batches/workload.php -O2 --job 1 --build-dir build/num-after -o num-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./num-before ./num-after --workload numeric-batches --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. The runner rotates the three
engines over 15 rounds of 31,250 batches (two million values per case).
It checks every checksum and fails if any optimized median exceeds 1.30
times the Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. The table shows
median elapsed times in milliseconds and ratios computed before rounding.
Results depend on runtime types, the distribution of values and host load.

| Case | Expression added to `$sum` | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| sum | `$v` | 3.18 | 3.32 | 12.90 | 0.246 | 0.257 |
| add | `$v + 3` | 17.69 | 17.33 | 17.51 | 1.010 | 0.989 |
| diff | `$v - 2` | 18.24 | 16.73 | 17.59 | 1.037 | 0.951 |
| mul | `$v * 3` | 17.95 | 16.07 | 17.33 | 1.036 | 0.928 |
| square | `$v * $v` | 26.74 | 16.51 | 17.43 | 1.535 | 0.947 |
| linear | `$v * 3 + 1` | 19.18 | 19.96 | 22.19 | 0.865 | 0.900 |
| neg | `-$v` | 24.56 | 16.14 | 17.20 | 1.428 | 0.938 |
| absolute | `abs($v)` | 21.31 | 15.75 | 35.74 | 0.596 | 0.441 |
| minimum | `min($v, 12)` | 53.39 | 14.00 | 39.83 | 1.340 | 0.352 |
| maximum | `max(0, $v)` | 50.31 | 16.95 | 42.10 | 1.195 | 0.403 |
| clamp | `min(20, max(0, $v))` | 113.27 | 18.82 | 57.68 | 1.964 | 0.326 |
| divide | `intdiv($v, 3)` | 70.43 | 31.84 | 56.12 | 1.255 | 0.567 |
| modulo | `$v % 7` | 47.76 | 36.35 | 37.69 | 1.267 | 0.964 |
| mask | `$v & 15` | 53.85 | 17.02 | 18.20 | 2.958 | 0.935 |
| bits | `$v \| 2` | 55.16 | 16.41 | 18.62 | 2.962 | 0.881 |
| toggle | `$v ^ 7` | 53.55 | 15.83 | 18.41 | 2.908 | 0.860 |
| shift | `$v >> 2` | 55.64 | 15.98 | 19.50 | 2.854 | 0.820 |
| double | `$v << 1` | 53.03 | 16.31 | 19.36 | 2.739 | 0.843 |
| cast | `(int)$v` | 16.05 | 13.24 | 20.65 | 0.777 | 0.641 |
| intval | `intval($v)` | 16.62 | 14.56 | 20.77 | 0.800 | 0.701 |
| positive | `$v > 0 ? $v : 0` | 45.38 | 21.64 | 19.99 | 2.270 | 1.082 |
| fallback | `$v ?? 0` | 21.41 | 21.64 | 18.87 | 1.134 | 1.147 |
| odd | `(int)(($v & 1) !== 0)` | 40.22 | 22.47 | 45.31 | 0.888 | 0.496 |
| compare | `$v <=> 0` | 47.82 | 20.60 | 31.33 | 1.526 | 0.657 |
