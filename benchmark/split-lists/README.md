# Destructuring explode results

The 40 cases assign split fields to local variables in a loop and
measure lengths, trim a token or compare a label. The `list` and
`wide` groups read strings with single-byte and multi-byte separators.
The `field`, `nested` and `default` groups read fields from a row,
including a nullable field with a literal default. The inputs include
empty fields and trailing data after the last requested token.
Each case warms up for 500 batches. Timing includes construction of the
three 64-entry inputs and computing the final sum.

For a nonempty literal separator and a fixed limit, the compiler can
scan directly to the requested tokens. A positive limit preserves
the final remainder. A negative limit requires checking that enough
trailing tokens exist. All selected strings are copied before the
first assignment, so a destination can be the source of the split.
The ordinary path handles missing tokens, conversions, references
and writes that may release an object. It issues missing-key warnings
in assignment order, so an exception in a warning handler leaves any
earlier assignments in place.

The [runtime fixture](../../tests/compiler/operator/split-lists.phpt)
checks repeated targets, overwriting the input, skipped and empty
tokens, binary separators, limits, overloaded offsets, warnings and
exceptions. The [compiler test](../../phpunit/src/SplitListTest.php)
checks capture order and excludes computed inputs, dynamic separators,
dynamic limits and lists guaranteed to exceed the limit.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/split-lists/workload.php -O2 --job 1 --build-dir build/splitlist-before -o splitlist-before
php bin/tpc.php benchmark/split-lists/workload.php -O2 --job 1 --build-dir build/splitlist-after -o splitlist-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./splitlist-before ./splitlist-after --workload split-lists --rounds 15 --iterations 31250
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
ldd ./splitlist-before ./splitlist-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 1 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.631 for
`fieldThree`. The geometric mean of the time ratios changed from 1.058 to 0.428.

All 40 cases were faster than both the previous TypePHP executable and
Zend PHP. The nested split and label test (`nestedMatch`) took 161.28 ms,
down from 362.04 ms. Zend took 274.59 ms.

Of 38 previous benchmark sources, only [string batches](../string-batches/README.md)
generated different C++ after this change. The `parts` case took 42.24 ms,
down from 62.26 ms in the prior build. Zend took 72.43 ms. All 48 cases
passed over nine rounds of 9,600 iterations with a maximum ratio of
1.246 for `regex`.

| Case | Assignment and use | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listPair | `[$a, $b] = explode(':', $line); $sum += strlen($a) + strlen($b);` | 312.57 | 134.04 | 345.98 | 0.903 | 0.387 |
| listRest | `[$a, $b] = explode(':', $line, 2); $sum += strlen($b);` | 197.79 | 116.60 | 220.30 | 0.898 | 0.529 |
| listStart | `[$a] = explode(':', $line); $sum += strlen($a);` | 295.42 | 71.76 | 311.72 | 0.948 | 0.230 |
| listMiddle | `[, $b] = explode(':', $line); $sum += strlen($b);` | 301.81 | 88.95 | 320.87 | 0.941 | 0.277 |
| listThree | `[$a, $b, $c] = explode(':', $line, 3); $sum += strlen($a) + strlen($b) + strlen($c);` | 244.27 | 182.66 | 303.97 | 0.804 | 0.601 |
| listSkip | `[$a, , $c] = explode(':', $line); $sum += strlen($a) + strlen($c);` | 328.78 | 155.68 | 346.27 | 0.949 | 0.450 |
| listTrim | `[$a, $b] = explode(':', $line, -1); $sum += strlen(trim($b));` | 343.26 | 160.31 | 380.93 | 0.901 | 0.421 |
| listMatch | `[$a, $b] = explode(':', $line, 2); if ($a === 'red') { $sum += strlen($b); }` | 229.61 | 128.15 | 232.42 | 0.988 | 0.551 |
| widePair | `[$a, $b] = explode('::', $line); $sum += strlen($a) + strlen($b);` | 400.40 | 137.50 | 401.10 | 0.998 | 0.343 |
| wideRest | `[$a, $b] = explode('::', $line, 2); $sum += strlen($b);` | 256.30 | 122.75 | 256.59 | 0.999 | 0.478 |
| wideStart | `[$a] = explode('::', $line); $sum += strlen($a);` | 369.97 | 79.38 | 367.31 | 1.007 | 0.216 |
| wideMiddle | `[, $b] = explode('::', $line); $sum += strlen($b);` | 367.68 | 98.60 | 365.84 | 1.005 | 0.270 |
| wideThree | `[$a, $b, $c] = explode('::', $line, 3); $sum += strlen($a) + strlen($b) + strlen($c);` | 326.64 | 190.55 | 344.03 | 0.949 | 0.554 |
| wideSkip | `[$a, , $c] = explode('::', $line); $sum += strlen($a) + strlen($c);` | 399.59 | 165.85 | 395.86 | 1.009 | 0.419 |
| wideTrim | `[$a, $b] = explode('::', $line, -1); $sum += strlen(trim($b));` | 392.57 | 158.91 | 423.40 | 0.927 | 0.375 |
| wideMatch | `[$a, $b] = explode('::', $line, 2); if ($a === 'red') { $sum += strlen($b); }` | 274.22 | 126.30 | 254.47 | 1.078 | 0.496 |
| fieldPair | `[$a, $b] = explode(':', $line['text']); $sum += strlen($a) + strlen($b);` | 393.95 | 153.83 | 367.45 | 1.072 | 0.419 |
| fieldRest | `[$a, $b] = explode(':', $line['text'], 2); $sum += strlen($b);` | 257.73 | 139.19 | 236.92 | 1.088 | 0.588 |
| fieldStart | `[$a] = explode(':', $line['text']); $sum += strlen($a);` | 351.70 | 97.09 | 334.83 | 1.050 | 0.290 |
| fieldMiddle | `[, $b] = explode(':', $line['text']); $sum += strlen($b);` | 353.86 | 104.99 | 327.84 | 1.079 | 0.320 |
| fieldThree | `[$a, $b, $c] = explode(':', $line['text'], 3); $sum += strlen($a) + strlen($b) + strlen($c);` | 325.22 | 198.63 | 314.72 | 1.033 | 0.631 |
| fieldSkip | `[$a, , $c] = explode(':', $line['text']); $sum += strlen($a) + strlen($c);` | 381.63 | 175.11 | 365.54 | 1.044 | 0.479 |
| fieldTrim | `[$a, $b] = explode(':', $line['text'], -1); $sum += strlen(trim($b));` | 375.66 | 168.52 | 401.92 | 0.935 | 0.419 |
| fieldMatch | `[$a, $b] = explode(':', $line['text'], 2); if ($a === 'red') { $sum += strlen($b); }` | 272.59 | 144.02 | 254.08 | 1.073 | 0.567 |
| nestedPair | `[$a, $b] = explode(':', $line['meta']['text']); $sum += strlen($a) + strlen($b);` | 470.66 | 170.79 | 400.13 | 1.176 | 0.427 |
| nestedRest | `[$a, $b] = explode(':', $line['meta']['text'], 2); $sum += strlen($b);` | 343.70 | 156.66 | 264.72 | 1.298 | 0.592 |
| nestedStart | `[$a] = explode(':', $line['meta']['text']); $sum += strlen($a);` | 436.95 | 111.66 | 354.72 | 1.232 | 0.315 |
| nestedMiddle | `[, $b] = explode(':', $line['meta']['text']); $sum += strlen($b);` | 437.52 | 121.05 | 358.06 | 1.222 | 0.338 |
| nestedThree | `[$a, $b, $c] = explode(':', $line['meta']['text'], 3); $sum += strlen($a) + strlen($b) + strlen($c);` | 415.83 | 213.10 | 352.46 | 1.180 | 0.605 |
| nestedSkip | `[$a, , $c] = explode(':', $line['meta']['text']); $sum += strlen($a) + strlen($c);` | 458.69 | 183.89 | 393.94 | 1.164 | 0.467 |
| nestedTrim | `[$a, $b] = explode(':', $line['meta']['text'], -1); $sum += strlen(trim($b));` | 460.16 | 183.82 | 420.98 | 1.093 | 0.437 |
| nestedMatch | `[$a, $b] = explode(':', $line['meta']['text'], 2); if ($a === 'red') { $sum += strlen($b); }` | 362.04 | 161.28 | 274.59 | 1.318 | 0.587 |
| defaultPair | `[$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a'); $sum += strlen($a) + strlen($b);` | 398.84 | 149.87 | 353.79 | 1.127 | 0.424 |
| defaultRest | `[$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a', 2); $sum += strlen($b);` | 312.67 | 142.05 | 245.41 | 1.274 | 0.579 |
| defaultStart | `[$a] = explode(':', $line['alias'] ?? 'x:y:z:w:a'); $sum += strlen($a);` | 372.37 | 89.68 | 321.47 | 1.158 | 0.279 |
| defaultMiddle | `[, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a'); $sum += strlen($b);` | 364.33 | 110.23 | 322.89 | 1.128 | 0.341 |
| defaultThree | `[$a, $b, $c] = explode(':', $line['alias'] ?? 'x:y:z:w:a', 3); $sum += strlen($a) + strlen($b) + strlen($c);` | 377.92 | 204.70 | 326.48 | 1.158 | 0.627 |
| defaultSkip | `[$a, , $c] = explode(':', $line['alias'] ?? 'x:y:z:w:a'); $sum += strlen($a) + strlen($c);` | 407.52 | 177.25 | 353.78 | 1.152 | 0.501 |
| defaultTrim | `[$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a', -1); $sum += strlen(trim($b));` | 433.14 | 168.36 | 416.09 | 1.041 | 0.405 |
| defaultMatch | `[$a, $b] = explode(':', $line['alias'] ?? 'x:y:z:w:a', 2); if ($a === 'red') { $sum += strlen($b); }` | 318.34 | 145.89 | 267.51 | 1.190 | 0.545 |
