# Reducing rows with arrow functions

Each batch has 64 rows. Twenty expressions run once with a typed static
callback (`static fn(int $s, array $r): int`) and once with an untyped
callback (`fn($s, $r)`). Both use the same input. The initial value is
1,000 for minima, 10,000 for balances and zero otherwise. The checksum
adds up the result of every `array_reduce` call.

The generated loop holds an integer accumulator until all rows succeed.
It checks field types and intermediate arithmetic for overflow. Boolean
conditions short circuit and only the selected arm of each conditional
reads fields. If a row would require PHP evaluation, the ordinary
callback starts from the original seed. The loop does not expose any
partial sum. Expressions with dynamic offsets, dynamically typed captures,
side effects or an unsupported initial value use the original callback.
See [reductions with scalar captures](../reduce-captures/README.md)
for examples that import integers or strings.

The [runtime test](../../tests/compiler/operator/reduce-callbacks.phpt)
checks empty input, mixed keys, a variable seed, missing fields, nested
branches, references, overloaded offsets, overflow and type errors. The
[compiler test](../../phpunit/src/ReduceCallbackTest.php) checks arithmetic
guards, the retained callback and cases that must skip the optimization.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/reduce-callbacks/workload.php -O2 --job 1 --build-dir build/reduce-before -o reduce-before
php bin/tpc.php benchmark/reduce-callbacks/workload.php -O2 --job 1 --build-dir build/reduce-after -o reduce-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./reduce-before ./reduce-after --workload reduce-callbacks --rounds 15 --iterations 31250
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
ldd ./reduce-before ./reduce-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 24 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.262 for
`plainNested`. The geometric mean of the time ratios changed from 1.301 to 0.148.

All 40 medians were lower than both the baseline and Zend medians.
The lowest ratio was 0.087 for `typedDefault`. In `typedNet`, the median
fell from 237.07 to 24.56 ms compared with 130.65 ms for Zend. These
inputs use the direct loop. The runtime test exercises replay separately.

The affected suite passed 1,039 PHPUnit tests (4,615 assertions) and
46 PHPTs. The standalone O2 regression program matched `php -n`.

Of the previous 42 benchmark translation units, 40 were byte-identical.
The change to missing-key diagnostics affected the fallback code in
[filter-callbacks](../filter-callbacks/README.md) and
[map-callbacks](../map-callbacks/README.md). Both were rebuilt and
compared with their previously optimized binaries and Zend for nine
rounds of 9,600 batches. All 80 checksums matched. The highest ratios
to Zend were 0.387 and 0.507, respectively. Of the 80 medians, 33 were
higher than in those previous TypePHP binaries. The largest increase was
`keyedDefault` from 9.24 to 10.81 ms (+17.0%), compared with 38.16 ms
for Zend. These additional checks are separate from the table below.

| Case | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| typedSum | `$s + $r['price']` | 177.59 | 13.20 | 116.09 | 1.530 | 0.114 |
| typedNested | `$s + $r['info']['fee']` | 227.16 | 32.84 | 135.68 | 1.674 | 0.242 |
| typedDefault | `$s + ($r['bonus'] ?? 0)` | 206.28 | 11.60 | 133.37 | 1.547 | 0.087 |
| typedUnits | `$s + $r['qty'] * $r['price']` | 238.82 | 25.74 | 145.64 | 1.640 | 0.177 |
| typedNet | `$s + $r['price'] - $r['discount']` | 237.07 | 24.56 | 130.65 | 1.815 | 0.188 |
| typedDifference | `$s + ($r['price'] - $r['discount'])` | 240.82 | 24.81 | 133.87 | 1.799 | 0.185 |
| typedBalance | `$s - $r['price']` | 183.59 | 13.33 | 112.02 | 1.639 | 0.119 |
| typedLength | `$s + strlen($r['name'])` | 123.37 | 12.90 | 128.52 | 0.960 | 0.100 |
| typedMin | `min($s, $r['price'])` | 192.75 | 13.26 | 131.28 | 1.468 | 0.101 |
| typedMax | `max($s, $r['price'])` | 195.81 | 13.80 | 134.86 | 1.452 | 0.102 |
| typedActive | `$s + ($r['active'] ? 1 : 0)` | 142.02 | 16.57 | 130.14 | 1.091 | 0.127 |
| typedStatus | `$s + ($r['status'] === 'paid' ? 1 : 0)` | 149.58 | 15.85 | 142.91 | 1.047 | 0.111 |
| typedOptional | `$s + (isset($r['bonus']) ? 1 : 0)` | 118.34 | 13.59 | 129.17 | 0.916 | 0.105 |
| typedThreshold | `$s + ($r['qty'] >= 3 ? 1 : 0)` | 166.57 | 14.49 | 140.86 | 1.182 | 0.103 |
| typedSelected | `$s + ($r['active'] ? $r['price'] : 0)` | 208.25 | 26.47 | 143.97 | 1.446 | 0.184 |
| typedPaid | `$r['status'] === 'paid' ? $s + $r['price'] : $s` | 183.51 | 20.30 | 151.76 | 1.209 | 0.134 |
| typedCost | `$r['active'] ? $s + $r['qty'] * $r['price'] : $s` | 242.87 | 35.47 | 149.85 | 1.621 | 0.237 |
| typedEither | `$s + ($r['active'] \|\| $r['qty'] > 3 ? 1 : 0)` | 194.49 | 21.24 | 141.67 | 1.373 | 0.150 |
| typedBoth | `$s + ($r['active'] && $r['status'] === 'paid' ? $r['qty'] : 0)` | 270.53 | 33.81 | 164.80 | 1.642 | 0.205 |
| typedChoice | `$s + ($r['active'] ? $r['price'] : $r['discount'])` | 214.34 | 31.84 | 146.75 | 1.461 | 0.217 |
| plainSum | `$s + $r['price']` | 130.33 | 13.61 | 104.02 | 1.253 | 0.131 |
| plainNested | `$s + $r['info']['fee']` | 166.12 | 32.96 | 125.63 | 1.322 | 0.262 |
| plainDefault | `$s + ($r['bonus'] ?? 0)` | 149.77 | 14.57 | 120.46 | 1.243 | 0.121 |
| plainUnits | `$s + $r['qty'] * $r['price']` | 189.97 | 27.64 | 130.09 | 1.460 | 0.212 |
| plainNet | `$s + $r['price'] - $r['discount']` | 206.01 | 25.15 | 120.04 | 1.716 | 0.209 |
| plainDifference | `$s + ($r['price'] - $r['discount'])` | 195.03 | 23.73 | 125.43 | 1.555 | 0.189 |
| plainBalance | `$s - $r['price']` | 137.52 | 12.98 | 105.78 | 1.300 | 0.123 |
| plainLength | `$s + strlen($r['name'])` | 108.86 | 13.15 | 118.76 | 0.917 | 0.111 |
| plainMin | `min($s, $r['price'])` | 184.11 | 14.24 | 121.21 | 1.519 | 0.117 |
| plainMax | `max($s, $r['price'])` | 183.08 | 14.21 | 124.09 | 1.475 | 0.115 |
| plainActive | `$s + ($r['active'] ? 1 : 0)` | 112.52 | 16.76 | 122.32 | 0.920 | 0.137 |
| plainStatus | `$s + ($r['status'] === 'paid' ? 1 : 0)` | 139.72 | 16.38 | 135.22 | 1.033 | 0.121 |
| plainOptional | `$s + (isset($r['bonus']) ? 1 : 0)` | 98.61 | 13.61 | 123.05 | 0.801 | 0.111 |
| plainThreshold | `$s + ($r['qty'] >= 3 ? 1 : 0)` | 107.35 | 13.34 | 137.41 | 0.781 | 0.097 |
| plainSelected | `$s + ($r['active'] ? $r['price'] : 0)` | 178.52 | 27.09 | 131.69 | 1.356 | 0.206 |
| plainPaid | `$r['status'] === 'paid' ? $s + $r['price'] : $s` | 158.24 | 19.87 | 144.49 | 1.095 | 0.138 |
| plainCost | `$r['active'] ? $s + $r['qty'] * $r['price'] : $s` | 194.09 | 35.35 | 140.96 | 1.377 | 0.251 |
| plainEither | `$s + ($r['active'] \|\| $r['qty'] > 3 ? 1 : 0)` | 129.17 | 19.93 | 134.44 | 0.961 | 0.148 |
| plainBoth | `$s + ($r['active'] && $r['status'] === 'paid' ? $r['qty'] : 0)` | 199.33 | 32.87 | 151.50 | 1.316 | 0.217 |
| plainChoice | `$s + ($r['active'] ? $r['price'] : $r['discount'])` | 188.45 | 31.57 | 135.22 | 1.394 | 0.233 |
