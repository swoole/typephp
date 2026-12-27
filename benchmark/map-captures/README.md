# Mapping with captured integers and strings

Every batch maps 64 inputs using an arrow function and values from its
enclosing function. The workload uses integer lists for scaling and
clamping, string lists for affixes and formatting, and string-keyed
records for price adjustments, nested fields and building new records.
The arguments are a factor of 3, an offset of 7, a limit of 120 and the
strings `user`, `.png` and `:`. The checksum includes the total result count
and a CRC of the last serialized output, including keys and ordering.

The compiler copies eligible scalar locals once before walking the array.
The generated loop can then reuse the same snapshot in multiple terms or
record entries. It checks integer overflow and string field types before
publishing a result. On failure it discards partial output and runs the
ordinary callback. Dynamic offsets, updates and captures of unknown type
keep the original implementation.

The [runtime test](../../tests/compiler/operator/map-captures.phpt) checks
name collisions, changing outer values between calls, binary strings,
integer overflow, mixed input, object conversions and errors. The
[compiler test](../../phpunit/src/MapCaptureTest.php) checks snapshot reuse
and fallback generation.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/map-captures/workload.php -O2 --job 1 --build-dir build/mapped-before -o mapped-before
php bin/tpc.php benchmark/map-captures/workload.php -O2 --job 1 --build-dir build/mapped-after -o mapped-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./mapped-before ./mapped-after --workload map-captures --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches (1,000,000 results per case). The runner rotates all three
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
ldd ./mapped-before ./mapped-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 22 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.570 for
`invoice`. The geometric mean of the time ratios changed from 1.180 to 0.304.

All optimized medians were below both comparison medians. None of
the 600 same-round comparisons exceeded 1.30 times Zend. The median
absolute deviation divided by the median time was 4.0% for optimized
TypePHP and 3.2% for Zend (median across cases). Generated C++ was
byte-identical for all 50 earlier benchmark workloads.

GCC issued three `-Wmaybe-uninitialized` diagnostics in both builds
when assigning integer `min` or `max` results to default-constructed
`php::Var` temporaries. These occur in the ordinary closure bodies,
which are retained for fallback. The specialized loop uses checked
integer operations and native integer temporaries.

| Case | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| add | `$v + $offset` | 35.48 | 9.50 | 51.43 | 0.690 | 0.185 |
| subtract | `$v - $offset` | 37.08 | 8.83 | 48.04 | 0.772 | 0.184 |
| remaining | `$limit - $v` | 34.87 | 9.87 | 47.84 | 0.729 | 0.206 |
| scale | `$v * $factor` | 36.50 | 9.22 | 49.63 | 0.736 | 0.186 |
| linear | `$v * $factor + $offset` | 37.80 | 9.49 | 60.20 | 0.628 | 0.158 |
| shift | `($v + $offset) * $factor` | 38.15 | 10.22 | 60.00 | 0.636 | 0.170 |
| clamp | `min($limit, max($offset, $v))` | 43.40 | 9.20 | 77.46 | 0.560 | 0.119 |
| floor | `max($offset, $v - $factor)` | 42.06 | 9.71 | 67.22 | 0.626 | 0.145 |
| ceiling | `min($limit, $v * $factor)` | 41.75 | 9.47 | 66.80 | 0.625 | 0.142 |
| distance | `($limit - $v) * $factor` | 36.19 | 10.19 | 59.41 | 0.609 | 0.172 |
| price | `$v['price'] + $offset` | 91.94 | 17.95 | 61.25 | 1.501 | 0.293 |
| discount | `$v['price'] - $offset` | 90.99 | 17.94 | 62.86 | 1.448 | 0.285 |
| quantity | `$v['qty'] * $factor` | 93.00 | 17.01 | 64.34 | 1.445 | 0.264 |
| total | `$v['qty'] * $v['price'] + $offset` | 126.14 | 23.73 | 76.78 | 1.643 | 0.309 |
| adjusted | `($v['price'] - $offset) * $v['qty']` | 124.57 | 22.72 | 69.66 | 1.788 | 0.326 |
| nested | `$v['meta']['x'] + $offset` | 113.61 | 25.21 | 76.37 | 1.488 | 0.330 |
| stock | `max($v['qty'] - $offset, 0)` | 124.75 | 16.54 | 71.83 | 1.737 | 0.230 |
| budget | `$limit - $v['price'] * $v['qty']` | 130.87 | 23.20 | 72.59 | 1.803 | 0.320 |
| units | `min($limit, $v['qty'] * $factor)` | 125.89 | 18.11 | 77.00 | 1.635 | 0.235 |
| bytes | `strlen($v['name']) + $offset` | 64.57 | 17.85 | 67.48 | 0.957 | 0.265 |
| prefix | `$prefix . $v` | 86.60 | 31.05 | 66.37 | 1.305 | 0.468 |
| suffix | `$v . $suffix` | 87.64 | 32.02 | 67.92 | 1.290 | 0.471 |
| both | `$prefix . $v . $suffix` | 93.08 | 38.92 | 97.99 | 0.950 | 0.397 |
| trim | `$prefix . trim($v)` | 141.16 | 29.55 | 89.27 | 1.581 | 0.331 |
| upper | `strtoupper($v) . $suffix` | 124.91 | 56.15 | 103.37 | 1.208 | 0.543 |
| lower | `$prefix . strtolower($v)` | 125.73 | 55.14 | 101.32 | 1.241 | 0.544 |
| join | `$prefix . $sep . $v` | 92.97 | 40.20 | 94.31 | 0.986 | 0.426 |
| interpolate | `"{$prefix}{$v}{$suffix}"` | 131.99 | 37.92 | 88.21 | 1.496 | 0.430 |
| version | `$v . $sep . $factor` | 91.22 | 40.28 | 107.51 | 0.848 | 0.375 |
| path | `$prefix . '/' . trim($v) . $suffix` | 172.21 | 38.59 | 138.03 | 1.248 | 0.280 |
| label | `$prefix . $v['name']` | 143.96 | 41.72 | 83.53 | 1.723 | 0.499 |
| key | `$prefix . $v['id']` | 166.88 | 46.11 | 111.05 | 1.503 | 0.415 |
| file | `$v['name'] . $suffix` | 142.43 | 41.96 | 82.05 | 1.736 | 0.511 |
| route | `$prefix . '/' . $v['meta']['x']` | 232.06 | 48.92 | 147.56 | 1.573 | 0.331 |
| pair | `$v['id'] . $sep . $v['name']` | 239.77 | 59.56 | 141.79 | 1.691 | 0.420 |
| format | `"{$prefix}{$v['id']}{$sep}{$v['name']}"` | 233.88 | 57.13 | 143.22 | 1.633 | 0.399 |
| tag | `$prefix . ($v['tag'] ?? 'none')` | 158.04 | 41.81 | 93.29 | 1.694 | 0.448 |
| name | `trim($v['name']) . $sep . $offset` | 232.51 | 47.75 | 155.72 | 1.493 | 0.307 |
| invoice | `['id' => $v['id'], 'price' => $v['price'] * $factor]` | 178.25 | 64.37 | 112.87 | 1.579 | 0.570 |
| record | `['key' => $prefix . $v['id'], 'stock' => $v['qty'] + $offset]` | 271.33 | 94.18 | 173.32 | 1.566 | 0.543 |
