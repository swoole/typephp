# Regular expressions in array callbacks

The 40 cases cover `array_filter`, `array_map`, `array_any`, `array_all`,
`array_find` and `array_find_key`. Each callback applies a literal regular
expression to a string or to a direct, nested or optional field. The
workload includes first and last matches, absent matches and full scans.
Filters preserve keys. Maps preserve the difference between 0, 1 and
false when returning a raw match. The checksum combines per-batch results
with a CRC of the last serialized output for filters and maps.

The [runtime test](../../tests/compiler/operator/regex-callbacks.phpt)
compares invalid UTF-8, empty input, references, key preservation, an
invalid pattern, short circuits and the PCRE error seen by ArrayAccess.
The [compiler test](../../phpunit/src/RegexCallbackTest.php) checks eligible
and ineligible callback bodies.

## Implementation

The compiler accepts a single two-argument `preg_match` call, optionally
negated, cast to bool or strictly compared with 1. It checks the type of
each argument it visits and probes only literal field paths. A query
stops as soon as its result is known.

Build against PHPX [`874acd0`](https://github.com/swoole/phpx/commit/874acd0857b82d27a463f2506e521de4619f75f0)
or later. PHPX exposes `typephp_try_preg_match` in `include/typephp_mixed_string.h`
and implements it in `src/typephp/typephp_call.cc`. It reuses the existing
PCRE cache checks for ordinary calls and callback loops. Each successful
probe runs PCRE once and writes its exact result into a fresh slot. A cold
pattern, an execution hook or a non-C character locale takes the ordinary
callback path. A later unsupported input discards partial results and
replays the callback. Only a prefix of cached matches with no user code
can be repeated, so the first observable operation sees the same PCRE
error. The compiler excludes compound conditions and output arguments.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX
with the cache helper described above for both programs. Follow the serial build
and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/regex-callbacks/workload.php -O2 --job 1 --build-dir build/regcb-before -o regcb-before
php bin/tpc.php benchmark/regex-callbacks/workload.php -O2 --job 1 --build-dir build/regcb-after -o regcb-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./regcb-before ./regcb-after --workload regex-callbacks --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches of 64 items after 128 warm-up batches. Short-circuit queries
may inspect fewer than 1,000,000 items. The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Build checks

For the local run, the CLI reported `PHP_DEBUG=0` and `Debug Build => no`.
The matching PHP 8.5 package's `php-config8.5` records `-g -O2` for C and
C++. The `-g` option requests symbols. The installed SDK defines
`ZEND_DEBUG` as 0. Both benchmark executables resolved the same
`libphp.so` and `libphpx.so` with `ldd`.

The PHPX CMake build used Release. The original 61 compile commands and
seven incremental compile commands used `-O2 -DNDEBUG`. Six of those
commands rebuilt the files affected by the new PHPX declaration.
Each TypePHP build emitted six `g++ -c`
commands with `-O2`, no debug flag and no overriding optimization level.
The PHP compiler driver only builds the executables. Timing takes place
inside each workload.

```sh
php -n -r 'var_dump(PHP_DEBUG, PHP_VERSION);'
php -n -i | grep 'Debug Build'
php-config --configure-options
ldd ./regcb-before ./regcb-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 8 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.699 for
`mapCode`. The geometric mean of the time ratios changed from 1.196 to 0.577.

All 40 optimized medians were lower than both baseline and Zend.
The geometric mean of optimized time divided by baseline time was 0.491
across 16 filters, 0.537 across 16 maps and 0.376 across eight queries.
Across all 600 same-round comparisons with Zend, the largest ratio was
0.984 for `mapNumberCheck` in round 5.

An earlier five-round screen with 1,536 batches used the compiler and
PHPX immediately before this change. Eight medians exceeded 1.30 times
Zend, with a maximum of 1.380 for `filterTag`. The table below uses
the common baseline and the same rebuilt PHPX for both executables.

### Effect on existing regex calls

The [previous 40 loops](../row-regex/README.md) also use the PHPX helper.
A separate six-round comparison rotated the same optimized loop executable
with each PHPX library and Zend on CPU 2 at 15,625 batches. All checksums
matched. With the new library the highest ratio of medians to Zend was
1.212 for `if_tag`. Compared with the previous library, the geometric mean
of time ratios was 1.009. The largest increase was 10.1% for `strict_tag`.
Of 240 same-round comparisons against Zend, 14 exceeded 1.30, with a
maximum of 3.452 for `if_ext`. This check is separate from the table.

### Callback results

| Case | Callback expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| filterText | `preg_match('~^[a-z]+$~', $s)` | 112.06 | 60.80 | 101.03 | 1.109 | 0.602 |
| filterTextCheck | `preg_match('~^[a-z]+$~', $s) === 1` | 116.13 | 60.12 | 109.98 | 1.056 | 0.547 |
| filterNumber | `preg_match('~^[0-9]+$~', $s)` | 104.96 | 52.12 | 95.48 | 1.099 | 0.546 |
| filterNumberCheck | `!preg_match('~^[0-9]+$~', $s)` | 106.18 | 58.21 | 99.42 | 1.068 | 0.585 |
| filterCode | `preg_match('~^A~', $r['code'])` | 134.88 | 69.53 | 118.26 | 1.141 | 0.588 |
| filterCodeCheck | `preg_match('~^A~', $r['code']) !== 1` | 139.52 | 68.85 | 117.91 | 1.183 | 0.584 |
| filterSlug | `preg_match('~^red-~i', $r['slug'])` | 125.42 | 57.68 | 106.06 | 1.183 | 0.544 |
| filterSlugCheck | `(bool) preg_match('~^red-~i', $r['slug'])` | 127.07 | 58.17 | 105.03 | 1.210 | 0.554 |
| filterPath | `preg_match('~/[a-z]+/~', $r['meta']['path'])` | 176.59 | 79.36 | 136.05 | 1.298 | 0.583 |
| filterPathCheck | `preg_match('~/[a-z]+/~', $r['meta']['path']) === 1` | 168.77 | 80.67 | 140.63 | 1.200 | 0.574 |
| filterTag | `preg_match('~^g~', $r['tag'] ?? '')` | 150.08 | 58.39 | 111.23 | 1.349 | 0.525 |
| filterTagCheck | `!preg_match('~^g~', $r['tag'] ?? '')` | 152.01 | 66.16 | 115.50 | 1.316 | 0.573 |
| filterLabel | `preg_match('~^.{3,}$~u', $r['meta']['label'] ?? '')` | 187.56 | 88.54 | 147.93 | 1.268 | 0.598 |
| filterLabelCheck | `preg_match('~^.{3,}$~u', $r['meta']['label'] ?? '') !== 1` | 185.06 | 92.81 | 150.90 | 1.226 | 0.615 |
| filterUnicode | `preg_match('~\\x{e9}$~u', $s)` | 123.39 | 71.71 | 116.34 | 1.061 | 0.616 |
| filterUnicodeCheck | `(bool) preg_match('~\\x{e9}$~u', $s)` | 123.48 | 68.55 | 115.71 | 1.067 | 0.592 |
| mapText | `preg_match('~^[a-z]+$~', $s)` | 100.83 | 59.59 | 86.51 | 1.166 | 0.689 |
| mapTextCheck | `preg_match('~^[a-z]+$~', $s) === 1` | 113.07 | 56.87 | 95.07 | 1.189 | 0.598 |
| mapNumber | `preg_match('~^[0-9]+$~', $s)` | 90.52 | 56.67 | 84.96 | 1.065 | 0.667 |
| mapNumberCheck | `!preg_match('~^[0-9]+$~', $s)` | 95.07 | 54.98 | 89.52 | 1.062 | 0.614 |
| mapCode | `preg_match('~^A~', $r['code'])` | 125.36 | 70.48 | 100.76 | 1.244 | 0.699 |
| mapCodeCheck | `preg_match('~^A~', $r['code']) !== 1` | 127.52 | 70.89 | 105.66 | 1.207 | 0.671 |
| mapSlug | `preg_match('~^red-~i', $r['slug'])` | 116.47 | 60.97 | 95.48 | 1.220 | 0.639 |
| mapSlugCheck | `(bool) preg_match('~^red-~i', $r['slug'])` | 117.40 | 62.34 | 103.28 | 1.137 | 0.604 |
| mapPath | `preg_match('~/[a-z]+/~', $r['meta']['path'])` | 157.63 | 77.78 | 120.66 | 1.306 | 0.645 |
| mapPathCheck | `preg_match('~/[a-z]+/~', $r['meta']['path']) === 1` | 161.77 | 79.19 | 126.97 | 1.274 | 0.624 |
| mapTag | `preg_match('~^g~', $r['tag'] ?? '')` | 143.68 | 63.56 | 100.17 | 1.434 | 0.634 |
| mapTagCheck | `!preg_match('~^g~', $r['tag'] ?? '')` | 136.75 | 61.62 | 104.75 | 1.305 | 0.588 |
| mapLabel | `preg_match('~^.{3,}$~u', $r['meta']['label'] ?? '')` | 166.91 | 88.28 | 132.36 | 1.261 | 0.667 |
| mapLabelCheck | `preg_match('~^.{3,}$~u', $r['meta']['label'] ?? '') !== 1` | 171.81 | 88.90 | 136.89 | 1.255 | 0.649 |
| mapUnicode | `preg_match('~\\x{e9}$~u', $s)` | 118.59 | 72.38 | 110.40 | 1.074 | 0.656 |
| mapUnicodeCheck | `(bool) preg_match('~\\x{e9}$~u', $s)` | 119.57 | 75.34 | 112.66 | 1.061 | 0.669 |
| anyEarly | `preg_match('~^B~', $s)` | 3.92 | 0.84 | 3.60 | 1.091 | 0.234 |
| anyLate | `preg_match('~^final$~', $s)` | 110.12 | 48.66 | 92.03 | 1.197 | 0.529 |
| allMissing | `!preg_match('~z~', $r['slug'])` | 126.90 | 54.12 | 102.78 | 1.235 | 0.527 |
| allPath | `preg_match('~^/api/~', $r['meta']['path'])` | 163.23 | 62.14 | 123.57 | 1.321 | 0.503 |
| findFirst | `preg_match('~^A~', $r['code'])` | 5.41 | 1.80 | 3.91 | 1.384 | 0.461 |
| findLast | `preg_match('~final~', $r['slug'])` | 135.78 | 58.10 | 105.08 | 1.292 | 0.553 |
| keyText | `preg_match('~^other~', $s)` | 103.38 | 49.72 | 95.36 | 1.084 | 0.521 |
| keyNested | `preg_match('~/final/~', $r['meta']['path'])` | 166.13 | 63.59 | 125.12 | 1.328 | 0.508 |
