# String transformations in array_map

Each batch contains 64 strings or 64 rows keyed by string. The list,
field, optional and nested groups apply the same ten expressions to
four sources. A third of the optional fields are absent. Inputs include
empty strings, `"0"`, whitespace, mixed case and already normalized text.
Checksums count the mapped elements and include the CRC of the final
serialized array to verify keys, value types and order.

For supported arrow functions the compiler checks the argument and
source types before reading the string. It tracks the byte range through
default trimming and constant `substr` bounds, in PHP evaluation order.
ASCII case changes preserve byte positions and the default trim set.
The outermost full case conversion determines the final case. A length
query needs only the final byte count. The map owns the resulting
strings and leaves the input intact.

The [runtime test](../../tests/compiler/operator/map-strings.phpt)
covers empty and binary data, sparse keys, form feed, negative bounds,
defaults, repeated case changes and fallback warnings and exceptions.
The [compiler test](../../phpunit/src/MapStringTest.php) checks code
generation and excludes dynamic bounds, custom trim masks, computed
defaults and unsupported functions.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/map-strings/workload.php -O2 --job 1 --build-dir build/mapstr-before -o mapstr-before
php bin/tpc.php benchmark/map-strings/workload.php -O2 --job 1 --build-dir build/mapstr-after -o mapstr-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./mapstr-before ./mapstr-after --workload map-strings --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (up to two million visited elements per case). The runner rotates all three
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
ldd ./mapstr-before ./mapstr-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 30 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.484 for
`nestedTrimLower`. The geometric mean of the time ratios changed from 1.323 to 0.345.

All 40 cases improved against the baseline. All 30 cases reading
fields exceeded the limit before this change. For example, `fieldSlice`
went from 369.70 to 69.48 ms against 199.52 ms for Zend.

### Regression check

Of the 47 preceding workloads, 46 generated identical C++. The remaining
[map workload](../map-callbacks/README.md) changed in the ordinary
callback to preserve missing-key diagnostics. Its 40 projection loops
matched after normalizing temporary names. A separate 9-round run with
9,600 iterations per case confirmed that all checksums matched. The
highest ratio to Zend was 0.508. Against the previous optimized binary,
23 medians increased, most notably `valuesNested` (15.26 to 16.72 ms,
compared with 40.52 ms for Zend).

| Case | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listLower | `strtolower(trim($v))` | 139.75 | 70.26 | 178.41 | 0.783 | 0.394 |
| listUpper | `strtoupper(trim($v))` | 138.41 | 64.13 | 172.13 | 0.804 | 0.373 |
| listTrimLower | `trim(strtolower($v))` | 136.77 | 69.45 | 172.45 | 0.793 | 0.403 |
| listLeft | `strtolower(ltrim($v))` | 136.38 | 64.72 | 167.33 | 0.815 | 0.387 |
| listRight | `strtoupper(rtrim($v))` | 133.35 | 65.84 | 174.54 | 0.764 | 0.377 |
| listLength | `strlen(trim($v))` | 90.03 | 34.43 | 126.95 | 0.709 | 0.271 |
| listCleanLength | `strlen(strtolower(trim($v)))` | 133.74 | 36.16 | 173.21 | 0.772 | 0.209 |
| listPrefix | `strtoupper(substr(trim($v), 0, 3))` | 284.35 | 59.43 | 226.14 | 1.257 | 0.263 |
| listSuffix | `substr(strtolower($v), -4)` | 204.25 | 40.98 | 184.03 | 1.110 | 0.223 |
| listSlice | `trim(substr($v, 1, -1))` | 137.41 | 54.99 | 169.34 | 0.811 | 0.325 |
| fieldLower | `strtolower(trim($r['name']))` | 297.40 | 92.36 | 195.45 | 1.522 | 0.473 |
| fieldUpper | `strtoupper(trim($r['name']))` | 302.92 | 86.82 | 198.42 | 1.527 | 0.438 |
| fieldTrimLower | `trim(strtolower($r['name']))` | 344.97 | 88.32 | 197.93 | 1.743 | 0.446 |
| fieldLeft | `strtolower(ltrim($r['name']))` | 295.50 | 76.38 | 202.13 | 1.462 | 0.378 |
| fieldRight | `strtoupper(rtrim($r['name']))` | 309.05 | 80.03 | 205.02 | 1.507 | 0.390 |
| fieldLength | `strlen(trim($r['name']))` | 228.65 | 50.11 | 159.81 | 1.431 | 0.314 |
| fieldCleanLength | `strlen(strtolower(trim($r['name'])))` | 279.70 | 50.34 | 214.00 | 1.307 | 0.235 |
| fieldPrefix | `strtoupper(substr(trim($r['name']), 0, 3))` | 359.87 | 81.03 | 253.45 | 1.420 | 0.320 |
| fieldSuffix | `substr(strtolower($r['name']), -4)` | 334.38 | 56.84 | 215.81 | 1.549 | 0.263 |
| fieldSlice | `trim(substr($r['name'], 1, -1))` | 369.70 | 69.48 | 199.52 | 1.853 | 0.348 |
| optionalLower | `strtolower(trim($r['tag'] ?? ' none '))` | 345.03 | 94.57 | 226.37 | 1.524 | 0.418 |
| optionalUpper | `strtoupper(trim($r['tag'] ?? ' none '))` | 348.87 | 90.48 | 239.19 | 1.459 | 0.378 |
| optionalTrimLower | `trim(strtolower($r['tag'] ?? ' none '))` | 392.05 | 94.31 | 226.27 | 1.733 | 0.417 |
| optionalLeft | `strtolower(ltrim($r['tag'] ?? ' none '))` | 347.71 | 90.02 | 233.51 | 1.489 | 0.386 |
| optionalRight | `strtoupper(rtrim($r['tag'] ?? ' none '))` | 359.56 | 83.34 | 245.17 | 1.467 | 0.340 |
| optionalLength | `strlen(trim($r['tag'] ?? ' none '))` | 267.48 | 54.65 | 180.05 | 1.486 | 0.304 |
| optionalCleanLength | `strlen(strtolower(trim($r['tag'] ?? ' none ')))` | 319.58 | 54.49 | 238.10 | 1.342 | 0.229 |
| optionalPrefix | `strtoupper(substr(trim($r['tag'] ?? ' none '), 0, 3))` | 424.58 | 88.07 | 289.92 | 1.464 | 0.304 |
| optionalSuffix | `substr(strtolower($r['tag'] ?? ' none '), -4)` | 361.44 | 62.50 | 239.49 | 1.509 | 0.261 |
| optionalSlice | `trim(substr($r['tag'] ?? ' none ', 1, -1))` | 393.25 | 81.23 | 225.60 | 1.743 | 0.360 |
| nestedLower | `strtolower(trim($r['meta']['title']))` | 358.10 | 102.12 | 224.07 | 1.598 | 0.456 |
| nestedUpper | `strtoupper(trim($r['meta']['title']))` | 349.11 | 95.12 | 222.67 | 1.568 | 0.427 |
| nestedTrimLower | `trim(strtolower($r['meta']['title']))` | 391.88 | 105.14 | 217.43 | 1.802 | 0.484 |
| nestedLeft | `strtolower(ltrim($r['meta']['title']))` | 353.62 | 100.49 | 225.68 | 1.567 | 0.445 |
| nestedRight | `strtoupper(rtrim($r['meta']['title']))` | 350.19 | 98.56 | 228.68 | 1.531 | 0.431 |
| nestedLength | `strlen(trim($r['meta']['title']))` | 263.76 | 64.65 | 190.85 | 1.382 | 0.339 |
| nestedCleanLength | `strlen(strtolower(trim($r['meta']['title'])))` | 324.82 | 65.50 | 229.35 | 1.416 | 0.286 |
| nestedPrefix | `strtoupper(substr(trim($r['meta']['title']), 0, 3))` | 399.09 | 93.98 | 282.75 | 1.411 | 0.332 |
| nestedSuffix | `substr(strtolower($r['meta']['title']), -4)` | 372.69 | 72.86 | 235.71 | 1.581 | 0.309 |
| nestedSlice | `trim(substr($r['meta']['title'], 1, -1))` | 407.54 | 84.74 | 220.86 | 1.845 | 0.384 |
