# Filtering rows with arrow functions

The workload applies ten predicates to 64 rows. The `count` cases use
`count(array_filter(...))`. The `keep` cases retain the keys of the
filtered array. The `values` and `keys` cases call `array_values` and
`array_keys` respectively. Each case accumulates the number of matches.
Its checksum also includes a CRC of the final serialized output, so
changes to row selection, keys and order affect the result.

For simple field tests the generated loop reads the callback parameter
directly. It preserves boolean short circuiting, the original array keys
and the distinction between ordinary and silent reads. It accepts a raw
field as a declared boolean result only if its value is a boolean.
If an argument, read or comparison requires PHP semantics beyond these
guards, the loop discards any partial result before invoking the original
callback through `array_filter`.

The [runtime test](../../tests/compiler/operator/filter-callbacks.phpt)
checks references, mixed keys, copy on write, nested boolean expressions,
warnings, type errors and observable offset reads. The
[code generation test](../../phpunit/src/FilterCallbackTest.php) checks
that dynamic offsets, captured booleans, call expressions, key filters and
unsupported type declarations stay on the ordinary callback path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/filter-callbacks/workload.php -O2 --job 1 --build-dir build/callbacks-before -o callbacks-before
php bin/tpc.php benchmark/filter-callbacks/workload.php -O2 --job 1 --build-dir build/callbacks-after -o callbacks-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./callbacks-before ./callbacks-after --workload filter-callbacks --rounds 15 --iterations 31250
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
ldd ./callbacks-before ./callbacks-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 13 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.403 for
`keysEither`. The geometric mean of the time ratios changed from 1.249 to 0.282.

All 40 medians were lower than both the baseline and Zend medians.
The lowest ratio to Zend was 0.175 for `keepRole`. The ten conditions
below are the bodies of `static fn(array $r): bool => ...`. The rows
contain all fields read by these predicates. The figures do not cover
inputs that force a replay of the callback.

The affected suite passed 1,032 PHPUnit tests (4,541 assertions) and
109 PHPTs. The standalone O2 regression program matched `php -n`.
Regenerating the previous 40 benchmark translation units produced
byte-identical C++ to the previous run.

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| countActive | `$r['active']` | 167.26 | 36.03 | 125.27 | 1.335 | 0.288 |
| countFlag | `$r['active'] === true` | 184.12 | 38.93 | 127.54 | 1.444 | 0.305 |
| countRole | `$r['role'] === 'admin'` | 146.60 | 23.29 | 129.27 | 1.134 | 0.180 |
| countOther | `$r['role'] !== 'guest'` | 155.02 | 29.88 | 136.46 | 1.136 | 0.219 |
| countRank | `$r['rank'] >= 3` | 170.04 | 33.57 | 135.82 | 1.252 | 0.247 |
| countExists | `isset($r['alias'])` | 150.29 | 29.79 | 121.34 | 1.239 | 0.245 |
| countFilled | `!empty($r['alias'])` | 148.56 | 31.55 | 120.40 | 1.234 | 0.262 |
| countPath | `$r['meta']['open']` | 215.10 | 45.28 | 154.61 | 1.391 | 0.293 |
| countBoth | `$r['active'] && $r['rank'] > 1` | 206.22 | 55.56 | 152.36 | 1.354 | 0.365 |
| countEither | `$r['active'] \|\| $r['role'] === 'admin'` | 189.49 | 55.74 | 145.36 | 1.304 | 0.383 |
| keepActive | `$r['active']` | 164.02 | 38.76 | 129.79 | 1.264 | 0.299 |
| keepFlag | `$r['active'] === true` | 173.02 | 39.07 | 128.66 | 1.345 | 0.304 |
| keepRole | `$r['role'] === 'admin'` | 145.00 | 22.55 | 128.88 | 1.125 | 0.175 |
| keepOther | `$r['role'] !== 'guest'` | 156.92 | 29.46 | 138.48 | 1.133 | 0.213 |
| keepRank | `$r['rank'] >= 3` | 170.27 | 33.32 | 138.12 | 1.233 | 0.241 |
| keepExists | `isset($r['alias'])` | 148.56 | 28.92 | 125.16 | 1.187 | 0.231 |
| keepFilled | `!empty($r['alias'])` | 147.48 | 30.54 | 120.52 | 1.224 | 0.253 |
| keepPath | `$r['meta']['open']` | 212.94 | 45.34 | 167.52 | 1.271 | 0.271 |
| keepBoth | `$r['active'] && $r['rank'] > 1` | 210.97 | 55.61 | 154.58 | 1.365 | 0.360 |
| keepEither | `$r['active'] \|\| $r['role'] === 'admin'` | 187.80 | 56.01 | 147.86 | 1.270 | 0.379 |
| valuesActive | `$r['active']` | 176.47 | 43.53 | 131.46 | 1.342 | 0.331 |
| valuesFlag | `$r['active'] === true` | 182.61 | 46.31 | 130.87 | 1.395 | 0.354 |
| valuesRole | `$r['role'] === 'admin'` | 153.74 | 24.23 | 133.95 | 1.148 | 0.181 |
| valuesOther | `$r['role'] !== 'guest'` | 158.72 | 33.82 | 146.74 | 1.082 | 0.230 |
| valuesRank | `$r['rank'] >= 3` | 171.51 | 37.69 | 147.00 | 1.167 | 0.256 |
| valuesExists | `isset($r['alias'])` | 156.78 | 37.95 | 131.29 | 1.194 | 0.289 |
| valuesFilled | `!empty($r['alias'])` | 155.56 | 34.55 | 128.72 | 1.209 | 0.268 |
| valuesPath | `$r['meta']['open']` | 213.66 | 48.84 | 175.48 | 1.218 | 0.278 |
| valuesBoth | `$r['active'] && $r['rank'] > 1` | 210.82 | 60.00 | 159.95 | 1.318 | 0.375 |
| valuesEither | `$r['active'] \|\| $r['role'] === 'admin'` | 191.14 | 61.58 | 153.46 | 1.246 | 0.401 |
| keysActive | `$r['active']` | 174.61 | 47.84 | 129.64 | 1.347 | 0.369 |
| keysFlag | `$r['active'] === true` | 186.65 | 45.80 | 131.47 | 1.420 | 0.348 |
| keysRole | `$r['role'] === 'admin'` | 151.87 | 26.47 | 137.07 | 1.108 | 0.193 |
| keysOther | `$r['role'] !== 'guest'` | 166.57 | 37.93 | 142.94 | 1.165 | 0.265 |
| keysRank | `$r['rank'] >= 3` | 180.84 | 39.45 | 145.33 | 1.244 | 0.271 |
| keysExists | `isset($r['alias'])` | 154.91 | 37.60 | 128.37 | 1.207 | 0.293 |
| keysFilled | `!empty($r['alias'])` | 144.86 | 34.43 | 130.12 | 1.113 | 0.265 |
| keysPath | `$r['meta']['open']` | 215.00 | 49.31 | 166.87 | 1.288 | 0.296 |
| keysBoth | `$r['active'] && $r['rank'] > 1` | 217.69 | 59.66 | 154.93 | 1.405 | 0.385 |
| keysEither | `$r['active'] \|\| $r['role'] === 'admin'` | 187.59 | 60.69 | 150.42 | 1.247 | 0.403 |
