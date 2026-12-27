# Testing individual tokens from explode

These 40 cases count matching strings across batches of 64 entries. The
first 18 cases read list values and the next 18 read a field on each row.
Four more cover nested and optional fields. Inputs contain empty strings,
zero, repeated separators, strings without a separator and multi-part
values. Every case runs 500 warm-up batches before timing.

A condition on one token can scan the source directly. With a positive
limit, the last token includes the unsplit remainder. A limit of zero
behaves like one. For a negative limit the scan verifies that enough
trailing tokens exist before accepting the requested token.

A missing token under `??` selects the literal default. `isset` is true for
both an empty token and the string zero, while `empty` treats both as
empty. A direct read that could require a missing-key warning uses the
ordinary implementation. The same applies when a separator is empty,
a source needs conversion, or a read could invoke PHP.

The [runtime fixture](../../tests/compiler/operator/split-tests.phpt)
covers positive and negative limits, binary strings, missing fields,
references, overloaded offsets and exceptions. The [compiler test](../../phpunit/src/SplitPredicateTest.php)
checks the fallback paths for computed arguments, unsafe indexes,
dynamic limits and nonliteral defaults.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/split-tests/workload.php -O2 --job 1 --build-dir build/parts-before -o parts-before
php bin/tpc.php benchmark/split-tests/workload.php -O2 --job 1 --build-dir build/parts-after -o parts-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./parts-before ./parts-after --workload split-tests --rounds 15 --iterations 31250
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
ldd ./parts-before ./parts-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 31 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.481 for
`rThird`. The geometric mean of the time ratios changed from 1.407 to 0.303.

All 40 medians fell below those of both the earlier TypePHP binary and
Zend. Checking `!empty(explode(':', $row['text'])[0])` took 59.60 ms,
down from 351.48 ms. Zend took 173.76 ms.

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| vFirst | `explode(':', $value)[0] === 'user'` | 99.52 | 37.59 | 158.56 | 0.628 | 0.237 |
| vPrefix | `explode(':', $value, 2)[0] !== 'admin'` | 98.64 | 33.10 | 163.63 | 0.603 | 0.202 |
| vBlank | `explode(':', $value)[0] === ''` | 85.19 | 29.09 | 157.45 | 0.541 | 0.185 |
| vPair | `(explode(':', $value)[1] ?? '') === 'id'` | 232.38 | 46.27 | 173.85 | 1.337 | 0.266 |
| vRest | `(explode(':', $value, 2)[1] ?? '') !== ''` | 222.92 | 42.73 | 179.66 | 1.241 | 0.238 |
| vLast | `(explode(':', $value)[2] ?? '0') === '0'` | 236.48 | 53.94 | 176.60 | 1.339 | 0.305 |
| vMissing | `(explode(':', $value)[1] ?? null) === null` | 234.06 | 39.69 | 166.78 | 1.403 | 0.238 |
| vZero | `(explode(':', $value, 2)[1] ?? null) === '0'` | 227.33 | 42.11 | 175.35 | 1.296 | 0.240 |
| vDefault | `'guest' === (explode(':', $value, 2)[1] ?? 'guest')` | 241.90 | 40.76 | 178.01 | 1.359 | 0.229 |
| vMulti | `(explode('::', $value, 2)[1] ?? '') === 'read'` | 224.62 | 40.23 | 159.21 | 1.411 | 0.253 |
| vBefore | `explode('::', $value, 2)[0] === 'perm'` | 101.11 | 40.41 | 143.64 | 0.704 | 0.281 |
| vIndex | `isset(explode(':', $value)[1])` | 191.18 | 37.94 | 153.86 | 1.242 | 0.247 |
| vThird | `isset(explode(':', $value)[2])` | 186.25 | 55.67 | 152.11 | 1.224 | 0.366 |
| vLimited | `isset(explode(':', $value, 2)[1])` | 183.78 | 37.70 | 157.95 | 1.164 | 0.239 |
| vEmpty | `empty(explode(':', $value)[1])` | 274.27 | 44.08 | 156.55 | 1.752 | 0.282 |
| vSet | `!empty(explode(':', $value, 2)[1])` | 273.68 | 38.65 | 152.91 | 1.790 | 0.253 |
| vKey | `!empty(explode(':', $value)[0])` | 272.31 | 40.41 | 159.80 | 1.704 | 0.253 |
| vNegative | `(explode(':', $value, -1)[0] ?? '') === 'user'` | 265.26 | 54.98 | 197.24 | 1.345 | 0.279 |
| rFirst | `explode(':', $row['text'])[0] === 'user'` | 267.27 | 68.04 | 186.43 | 1.434 | 0.365 |
| rPrefix | `explode(':', $row['text'], 2)[0] !== 'admin'` | 276.52 | 58.17 | 181.84 | 1.521 | 0.320 |
| rBlank | `explode(':', $row['text'])[0] === ''` | 263.94 | 59.78 | 178.72 | 1.477 | 0.334 |
| rPair | `(explode(':', $row['text'])[1] ?? '') === 'id'` | 316.49 | 62.70 | 194.27 | 1.629 | 0.323 |
| rRest | `(explode(':', $row['text'], 2)[1] ?? '') !== ''` | 327.04 | 63.42 | 198.71 | 1.646 | 0.319 |
| rLast | `(explode(':', $row['text'])[2] ?? '0') === '0'` | 322.43 | 76.68 | 189.70 | 1.700 | 0.404 |
| rMissing | `(explode(':', $row['text'])[1] ?? null) === null` | 325.31 | 62.25 | 184.42 | 1.764 | 0.338 |
| rZero | `(explode(':', $row['text'], 2)[1] ?? null) === '0'` | 328.63 | 63.45 | 195.56 | 1.680 | 0.324 |
| rDefault | `'guest' === (explode(':', $row['text'], 2)[1] ?? 'guest')` | 327.33 | 60.34 | 203.15 | 1.611 | 0.297 |
| rMulti | `(explode('::', $row['text'], 2)[1] ?? '') === 'read'` | 300.69 | 61.59 | 182.72 | 1.646 | 0.337 |
| rBefore | `explode('::', $row['text'], 2)[0] === 'perm'` | 252.78 | 57.34 | 166.11 | 1.522 | 0.345 |
| rIndex | `isset(explode(':', $row['text'])[1])` | 274.90 | 59.67 | 175.60 | 1.566 | 0.340 |
| rThird | `isset(explode(':', $row['text'])[2])` | 269.98 | 83.49 | 173.72 | 1.554 | 0.481 |
| rLimited | `isset(explode(':', $row['text'], 2)[1])` | 271.59 | 58.50 | 172.93 | 1.571 | 0.338 |
| rEmpty | `empty(explode(':', $row['text'])[1])` | 346.05 | 67.59 | 174.17 | 1.987 | 0.388 |
| rSet | `!empty(explode(':', $row['text'], 2)[1])` | 351.36 | 66.01 | 177.85 | 1.976 | 0.371 |
| rKey | `!empty(explode(':', $row['text'])[0])` | 351.48 | 59.60 | 173.76 | 2.023 | 0.343 |
| rNegative | `(explode(':', $row['text'], -1)[0] ?? '') === 'user'` | 332.90 | 81.74 | 219.00 | 1.520 | 0.373 |
| optional | `explode(':', $row['note'] ?? '', 2)[0] === 'user'` | 289.59 | 65.91 | 182.91 | 1.583 | 0.360 |
| fallback | `(explode(':', $row['note'] ?? '', 2)[1] ?? '') !== ''` | 340.42 | 69.02 | 191.83 | 1.775 | 0.360 |
| nested | `explode(':', $row['meta']['text'])[0] === 'user'` | 326.07 | 80.28 | 201.01 | 1.622 | 0.399 |
| deep | `isset(explode(':', $row['meta']['text'])[1])` | 320.45 | 66.51 | 194.78 | 1.645 | 0.341 |
