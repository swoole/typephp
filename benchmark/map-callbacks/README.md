# Mapping rows with arrow functions

The benchmark applies ten transformations to batches of 64 rows with
`array_map(static fn(array $r): T => ..., $input)`. The result type is
`int` for IDs, lengths and arithmetic, and `string` otherwise.

- `list` maps a packed list and retains the result.
- `keyed` maps the same rows indexed by a string code.
- `values` passes the keyed result to `array_values`.
- `join` joins the projected list with commas.

Each iteration consumes the result count or the joined string length.
A CRC of the final serialized array and joined string also contributes to
the checksum so that the checks cover keys, values and order.

For a single local array, the generated loop reads literal paths from
each row, checks the input and declared return types, and writes one
owned result under the original key. It uses Zend's case conversion and
trimming operations and checks integer arithmetic for overflow. If any
row needs ordinary PHP evaluation, the temporary array is released before
the original callback is run. Dynamic keys, mixed captures and multiple
arrays retain normal callback execution. See [map-captures](../map-captures/README.md)
for the later work on typed captures.

The [runtime test](../../tests/compiler/operator/map-callbacks.phpt)
covers sparse and string keys, embedded null bytes, references, copy on
write, offset overloading, missing keys, type errors and integer overflow.
The [compiler test](../../phpunit/src/MapCallbackTest.php) checks which
callback shapes generate a direct loop.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/map-callbacks/workload.php -O2 --job 1 --build-dir build/rowmaps-before -o rowmaps-before
php bin/tpc.php benchmark/map-callbacks/workload.php -O2 --job 1 --build-dir build/rowmaps-after -o rowmaps-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./rowmaps-before ./rowmaps-after --workload map-callbacks --rounds 15 --iterations 31250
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
ldd ./rowmaps-before ./rowmaps-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 27 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.521 for
`valuesUpper`. The geometric mean of the time ratios changed from 1.417 to 0.352.

All 40 medians were lower than the baseline and Zend medians.
The lowest ratio was 0.247 for `keyedDefault`. In `listTrim`, the largest
baseline ratio to Zend, the median fell from 200.87 to 42.08 ms compared
with 114.46 ms for Zend. The timing inputs take the direct path. The
runtime test checks fallback behavior separately.

The affected suite passed 1,038 PHPUnit tests (4,604 assertions) and
42 PHPTs. The standalone O2 regression program matched `php -n`.
Regenerating the previous 41 benchmark translation units produced
byte-identical C++ to the previous run.

| Case | Arrow expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listId | `$r['id']` | 107.06 | 23.75 | 85.58 | 1.251 | 0.277 |
| listName | `$r['name']` | 112.27 | 24.94 | 88.30 | 1.271 | 0.282 |
| listNested | `$r['info']['city']` | 147.96 | 35.64 | 103.88 | 1.424 | 0.343 |
| listDefault | `$r['label'] ?? 'unknown'` | 136.55 | 26.14 | 102.48 | 1.332 | 0.255 |
| listLower | `strtolower($r['name'])` | 215.26 | 56.56 | 142.99 | 1.505 | 0.396 |
| listUpper | `strtoupper($r['info']['city'])` | 259.51 | 77.05 | 162.93 | 1.593 | 0.473 |
| listTrim | `trim($r['name'])` | 200.87 | 42.08 | 114.46 | 1.755 | 0.368 |
| listLength | `strlen($r['name'])` | 106.66 | 24.12 | 90.37 | 1.180 | 0.267 |
| listPlus | `$r['id'] + 1` | 145.82 | 23.91 | 87.82 | 1.660 | 0.272 |
| listProduct | `$r['qty'] * $r['price']` | 178.99 | 33.21 | 105.89 | 1.690 | 0.314 |
| keyedId | `$r['id']` | 116.55 | 27.42 | 95.07 | 1.226 | 0.288 |
| keyedName | `$r['name']` | 123.31 | 28.80 | 96.03 | 1.284 | 0.300 |
| keyedNested | `$r['info']['city']` | 157.30 | 42.76 | 119.87 | 1.312 | 0.357 |
| keyedDefault | `$r['label'] ?? 'unknown'` | 147.87 | 27.25 | 110.39 | 1.339 | 0.247 |
| keyedLower | `strtolower($r['name'])` | 224.71 | 64.46 | 151.77 | 1.481 | 0.425 |
| keyedUpper | `strtoupper($r['info']['city'])` | 269.52 | 87.30 | 173.62 | 1.552 | 0.503 |
| keyedTrim | `trim($r['name'])` | 211.90 | 47.82 | 124.07 | 1.708 | 0.385 |
| keyedLength | `strlen($r['name'])` | 114.29 | 27.96 | 97.02 | 1.178 | 0.288 |
| keyedPlus | `$r['id'] + 1` | 149.88 | 28.07 | 95.67 | 1.567 | 0.293 |
| keyedProduct | `$r['qty'] * $r['price']` | 184.27 | 37.67 | 115.21 | 1.599 | 0.327 |
| valuesId | `$r['id']` | 120.52 | 32.65 | 100.96 | 1.194 | 0.323 |
| valuesName | `$r['name']` | 128.36 | 33.18 | 99.77 | 1.287 | 0.333 |
| valuesNested | `$r['info']['city']` | 163.23 | 49.49 | 121.50 | 1.343 | 0.407 |
| valuesDefault | `$r['label'] ?? 'unknown'` | 152.68 | 35.29 | 118.07 | 1.293 | 0.299 |
| valuesLower | `strtolower($r['name'])` | 231.31 | 66.59 | 156.72 | 1.476 | 0.425 |
| valuesUpper | `strtoupper($r['info']['city'])` | 278.82 | 95.65 | 183.75 | 1.517 | 0.521 |
| valuesTrim | `trim($r['name'])` | 217.41 | 54.18 | 129.91 | 1.673 | 0.417 |
| valuesLength | `strlen($r['name'])` | 117.62 | 32.22 | 102.46 | 1.148 | 0.314 |
| valuesPlus | `$r['id'] + 1` | 156.21 | 30.89 | 103.13 | 1.515 | 0.299 |
| valuesProduct | `$r['qty'] * $r['price']` | 191.15 | 41.92 | 117.22 | 1.631 | 0.358 |
| joinId | `$r['id']` | 121.00 | 40.80 | 102.03 | 1.186 | 0.400 |
| joinName | `$r['name']` | 128.74 | 35.67 | 99.92 | 1.288 | 0.357 |
| joinNested | `$r['info']['city']` | 159.33 | 48.09 | 116.97 | 1.362 | 0.411 |
| joinDefault | `$r['label'] ?? 'unknown'` | 152.05 | 35.25 | 113.29 | 1.342 | 0.311 |
| joinLower | `strtolower($r['name'])` | 227.27 | 70.01 | 154.67 | 1.469 | 0.453 |
| joinUpper | `strtoupper($r['info']['city'])` | 268.13 | 90.17 | 177.62 | 1.510 | 0.508 |
| joinTrim | `trim($r['name'])` | 209.67 | 56.50 | 127.40 | 1.646 | 0.443 |
| joinLength | `strlen($r['name'])` | 120.94 | 35.47 | 103.11 | 1.173 | 0.344 |
| joinPlus | `$r['id'] + 1` | 159.40 | 38.40 | 103.59 | 1.539 | 0.371 |
| joinProduct | `$r['qty'] * $r['price']` | 196.02 | 49.45 | 121.10 | 1.619 | 0.408 |
