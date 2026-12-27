# Arithmetic and filtering after foreach destructuring

The 40 cases unpack one to four columns before arithmetic, a string
comparison or a filter. `pair` reads positional columns, `record` reads
named fields and `nested` unpacks an inner list. `index` and `key`
include the iteration key in the sum. String fields alternate between
a fixed label and a generated identifier. Each case warms up for 500
batches. Timings include constructing the three 64-row inputs and
computing the final sum.

For an integer accumulator in a loop, the compiler checks the runtime
types of mixed locals before using native addition, subtraction,
multiplication or a string byte count. It checks each intermediate
operation for overflow and leaves the accumulator untouched until the
last addition succeeds. A miss executes the original expression.
Plain sums keep their existing fast path. Nested destructuring now
reads the parent into an owned local using the same assignment as a
leaf, before binding the children.

The [runtime fixture](../../tests/compiler/operator/row-destructuring.phpt)
checks references, user-defined offset reads, numeric strings, floats,
binary strings, invalid arguments and overflow. The
[compiler test](../../phpunit/src/RowDestructuringTest.php) checks the
order of the arithmetic guards and keeps increments and nested calls
on the ordinary evaluation path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-destructuring/workload.php -O2 --job 1 --build-dir build/unpack-before -o unpack-before
php bin/tpc.php benchmark/row-destructuring/workload.php -O2 --job 1 --build-dir build/unpack-after -o unpack-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./unpack-before ./unpack-after --workload row-destructuring --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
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
ldd ./unpack-before ./unpack-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 9 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.126 for
`recordActive`. The geometric mean of the time ratios changed from 0.852 to 0.715.

The largest baseline ratio was 1.539 for `keyProduct`. It dropped
from 117.21 to 74.25 ms, compared with 76.18 ms for Zend. Six cases
took longer than the previous TypePHP binary. The largest increase
was 6.4% for `indexActive`.

Of 37 previous workloads, two generated different C++ after this
change. Nine-round comparisons against their previous binaries also
passed the 1.30 limit. For [numeric batches](../numeric-batches/README.md)
the highest ratio was 1.176 at 15,625 iterations. The square sum
dropped from 7.87 to 6.16 ms. For [string batches](../string-batches/README.md)
the highest ratio was 1.186 at 9,600 iterations. The sum of two
string lengths after splitting took 60.09 ms, up from 59.91 ms.

| Case | Loop | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| pairOne | `foreach ($pairs as [$id]) { $sum += $id; }` | 10.65 | 10.33 | 38.53 | 0.276 | 0.268 |
| pairSum | `foreach ($pairs as [$id, $qty]) { $sum += $id + $qty; }` | 15.99 | 16.41 | 61.11 | 0.262 | 0.268 |
| pairProduct | `foreach ($pairs as [$id, $qty]) { $sum += $id * $qty; }` | 23.47 | 18.18 | 61.72 | 0.380 | 0.294 |
| pairSkip | `foreach ($pairs as [$id, $qty]) { if ($qty > 3) { $sum += $id; } }` | 16.20 | 15.38 | 58.34 | 0.278 | 0.264 |
| pairLength | `foreach ($pairs as [$id, , $name]) { $sum += $id + strlen($name); }` | 40.66 | 35.26 | 67.94 | 0.598 | 0.519 |
| pairMatch | `foreach ($pairs as [$id, , $name]) { if ($name === 'red') { $sum += $id; } }` | 33.01 | 30.14 | 60.30 | 0.547 | 0.500 |
| pairActive | `foreach ($pairs as [$id, , , $active]) { if ($active) { $sum += $id; } }` | 22.77 | 20.58 | 58.21 | 0.391 | 0.354 |
| pairWeight | `foreach ($pairs as [$id, $qty, $name, $active]) { if ($active) { $sum += $qty * $id + strlen($name); } }` | 69.56 | 49.85 | 108.21 | 0.643 | 0.461 |
| recordOne | `foreach ($rows as ['id' => $id]) { $sum += $id; }` | 32.03 | 27.28 | 46.61 | 0.687 | 0.585 |
| recordSum | `foreach ($rows as ['id' => $id, 'qty' => $qty]) { $sum += $id + $qty; }` | 48.09 | 44.81 | 70.81 | 0.679 | 0.633 |
| recordProduct | `foreach ($rows as ['id' => $id, 'qty' => $qty]) { $sum += $id * $qty; }` | 95.61 | 54.52 | 70.27 | 1.361 | 0.776 |
| recordSkip | `foreach ($rows as ['id' => $id, 'qty' => $qty]) { if ($qty > 3) { $sum += $id; } }` | 75.11 | 73.03 | 67.83 | 1.107 | 1.077 |
| recordLength | `foreach ($rows as ['id' => $id, 'name' => $name]) { $sum += $id + strlen($name); }` | 102.35 | 73.44 | 80.28 | 1.275 | 0.915 |
| recordMatch | `foreach ($rows as ['id' => $id, 'name' => $name]) { if ($name === 'red') { $sum += $id; } }` | 73.70 | 69.62 | 70.28 | 1.049 | 0.991 |
| recordActive | `foreach ($rows as ['id' => $id, 'active' => $active]) { if ($active) { $sum += $id; } }` | 80.00 | 78.89 | 70.03 | 1.142 | 1.126 |
| recordWeight | `foreach ($rows as ['id' => $id, 'qty' => $qty, 'name' => $name, 'active' => $active]) { if ($active) { $sum += $qty * $id + strlen($name); } }` | 178.56 | 135.80 | 131.12 | 1.362 | 1.036 |
| nestedOne | `foreach ($nested as ['data' => [$qty]]) { $sum += $qty; }` | 70.56 | 55.59 | 65.64 | 1.075 | 0.847 |
| nestedSum | `foreach ($nested as ['id' => $id, 'data' => [$qty]]) { $sum += $id + $qty; }` | 97.08 | 82.07 | 94.20 | 1.031 | 0.871 |
| nestedProduct | `foreach ($nested as ['id' => $id, 'data' => [$qty]]) { $sum += $id * $qty; }` | 128.08 | 90.11 | 92.31 | 1.388 | 0.976 |
| nestedSkip | `foreach ($nested as ['id' => $id, 'data' => [$qty]]) { if ($qty > 3) { $sum += $id; } }` | 109.24 | 100.87 | 90.45 | 1.208 | 1.115 |
| nestedLength | `foreach ($nested as ['id' => $id, 'data' => [, $name]]) { $sum += $id + strlen($name); }` | 128.65 | 91.21 | 103.72 | 1.240 | 0.879 |
| nestedMatch | `foreach ($nested as ['id' => $id, 'data' => [, $name]]) { if ($name === 'red') { $sum += $id; } }` | 104.00 | 87.34 | 95.96 | 1.084 | 0.910 |
| nestedActive | `foreach ($nested as ['id' => $id, 'data' => [, , $active]]) { if ($active) { $sum += $id; } }` | 109.81 | 92.23 | 93.80 | 1.171 | 0.983 |
| nestedWeight | `foreach ($nested as ['id' => $id, 'data' => [$qty, $name, $active]]) { if ($active) { $sum += $qty * $id + strlen($name); } }` | 192.79 | 142.11 | 143.33 | 1.345 | 0.991 |
| indexOne | `foreach ($pairs as $index => [$id]) { $sum += $index + $id; }` | 23.38 | 24.01 | 45.03 | 0.519 | 0.533 |
| indexSum | `foreach ($pairs as $index => [$id, $qty]) { $sum += $index + $id + $qty; }` | 27.04 | 28.50 | 66.21 | 0.408 | 0.430 |
| indexProduct | `foreach ($pairs as $index => [$id, $qty]) { $sum += $index + $id * $qty; }` | 74.32 | 35.46 | 65.09 | 1.142 | 0.545 |
| indexSkip | `foreach ($pairs as $index => [$id, $qty]) { if ($qty > 3) { $sum += $index + $id; } }` | 35.79 | 36.45 | 60.51 | 0.591 | 0.602 |
| indexLength | `foreach ($pairs as $index => [$id, , $name]) { $sum += $index + $id + strlen($name); }` | 95.12 | 64.57 | 70.71 | 1.345 | 0.913 |
| indexMatch | `foreach ($pairs as $index => [$id, , $name]) { if ($name === 'red') { $sum += $index + $id; } }` | 64.13 | 65.71 | 60.39 | 1.062 | 1.088 |
| indexActive | `foreach ($pairs as $index => [$id, , , $active]) { if ($active) { $sum += $index + $id; } }` | 30.28 | 32.22 | 60.17 | 0.503 | 0.535 |
| indexWeight | `foreach ($pairs as $index => [$id, $qty, $name, $active]) { if ($active) { $sum += $index + $qty * $id + strlen($name); } }` | 165.58 | 113.22 | 109.76 | 1.509 | 1.032 |
| keyOne | `foreach ($rows as $index => ['id' => $id]) { $sum += $index + $id; }` | 44.15 | 42.20 | 48.47 | 0.911 | 0.871 |
| keySum | `foreach ($rows as $index => ['id' => $id, 'qty' => $qty]) { $sum += $index + $id + $qty; }` | 71.49 | 64.34 | 74.75 | 0.956 | 0.861 |
| keyProduct | `foreach ($rows as $index => ['id' => $id, 'qty' => $qty]) { $sum += $index + $id * $qty; }` | 117.21 | 74.25 | 76.18 | 1.539 | 0.975 |
| keySkip | `foreach ($rows as $index => ['id' => $id, 'qty' => $qty]) { if ($qty > 3) { $sum += $index + $id; } }` | 78.08 | 73.90 | 73.63 | 1.060 | 1.004 |
| keyLength | `foreach ($rows as $index => ['id' => $id, 'name' => $name]) { $sum += $index + $id + strlen($name); }` | 112.01 | 77.31 | 83.88 | 1.335 | 0.922 |
| keyMatch | `foreach ($rows as $index => ['id' => $id, 'name' => $name]) { if ($name === 'red') { $sum += $index + $id; } }` | 74.24 | 74.08 | 74.20 | 1.000 | 0.998 |
| keyActive | `foreach ($rows as $index => ['id' => $id, 'active' => $active]) { if ($active) { $sum += $index + $id; } }` | 81.47 | 78.64 | 76.36 | 1.067 | 1.030 |
| keyWeight | `foreach ($rows as $index => ['id' => $id, 'qty' => $qty, 'name' => $name, 'active' => $active]) { if ($active) { $sum += $index + $qty * $id + strlen($name); } }` | 189.97 | 142.33 | 132.71 | 1.431 | 1.072 |
