# Searching runtime tables in loops

These 40 cases count matches in batches of 64 records. Inputs include
integers, strings, direct and nested fields and a field with a default.
The workload uses four-element arrays. It checks strict and loose
membership, search results compared with false or a specific key, and
key existence in a set built with `array_flip`.

For `in_array`, the generated scan accepts packed local tables and
integer or string needles. Loose comparisons of two strings use Zend's
numeric string rules. A comparison that could call user code or require
type coercion returns to the original expression. A loop that only counts
matches can accumulate them before updating the counter and the final
loop variable. On a guard miss, the original loop runs with both variables
unchanged. Nested and defaulted keys can use a direct lookup, including
when the stored value is null.

The [runtime test](../../tests/compiler/operator/table-searches.phpt)
covers references, sparse arrays, numeric strings, binary strings, partial
matches before fallback, and observable reads through `ArrayAccess`.
The [code generation test](../../phpunit/src/TableSearchTest.php)
also checks that computed arguments and dynamic comparison modes stay
on the ordinary path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/table-searches/workload.php -O2 --job 1 --build-dir build/tables-before -o tables-before
php bin/tpc.php benchmark/table-searches/workload.php -O2 --job 1 --build-dir build/tables-after -o tables-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./tables-before ./tables-after --workload table-searches --rounds 15 --iterations 31250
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
ldd ./tables-before ./tables-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 8 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.246 for
`numExists`. The geometric mean of the time ratios changed from 0.955 to 0.736.

Five medians were higher than Zend's. Twelve were higher than the earlier
TypePHP executable's. The largest increase was `numKey`, from 49.62 to
57.83 ms (+16.5%), compared with 64.72 ms on Zend. The search for a
specific associative key uses the ordinary search operation.

The affected suite passed 1,025 PHPUnit tests (4,467 assertions) and
90 PHPTs. The standalone optimized regression program matched `php -n`.
Regenerating the previous 39 benchmark translation units produced
byte-identical C++ to the previous run.

| Case | Condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| numStrict | `in_array($value, $codes, true)` | 29.50 | 14.61 | 20.74 | 1.423 | 0.705 |
| numLoose | `in_array($value, $codes)` | 28.81 | 12.43 | 42.40 | 0.680 | 0.293 |
| numFound | `array_search($value, $codes, true) !== false` | 28.23 | 27.87 | 58.61 | 0.482 | 0.475 |
| numMissing | `array_search($value, $codes) === false` | 29.17 | 26.10 | 56.89 | 0.513 | 0.459 |
| numFirst | `array_search($value, $codes, true) === 0` | 48.73 | 51.25 | 63.39 | 0.769 | 0.809 |
| numKey | `array_search($value, $codeMap, true) === 'first'` | 49.62 | 57.83 | 64.72 | 0.767 | 0.894 |
| numKeyLoose | `array_search($value, $codeMap) === 'first'` | 55.93 | 60.01 | 62.54 | 0.894 | 0.960 |
| numExists | `array_key_exists($value, $codeSet)` | 28.17 | 28.92 | 23.22 | 1.213 | 1.246 |
| strStrict | `in_array($value, $roles, true)` | 32.74 | 18.52 | 22.95 | 1.426 | 0.807 |
| strLoose | `in_array($value, $roles)` | 38.31 | 20.57 | 23.29 | 1.644 | 0.883 |
| strFound | `array_search($value, $roles, true) !== false` | 32.62 | 28.77 | 79.62 | 0.410 | 0.361 |
| strMissing | `array_search($value, $roles) === false` | 37.26 | 32.39 | 60.91 | 0.612 | 0.532 |
| strFirst | `array_search($value, $roles, true) === 0` | 58.22 | 57.14 | 85.00 | 0.685 | 0.672 |
| strKey | `array_search($value, $roleMap, true) === 'first'` | 66.22 | 65.20 | 83.99 | 0.788 | 0.776 |
| strKeyLoose | `array_search($value, $roleMap) === 'first'` | 68.73 | 64.99 | 66.44 | 1.035 | 0.978 |
| strExists | `array_key_exists($value, $roleSet)` | 20.77 | 21.43 | 26.48 | 0.785 | 0.809 |
| fieldStrict | `in_array($row['code'], $codes, true)` | 57.16 | 37.75 | 38.30 | 1.492 | 0.985 |
| fieldLoose | `in_array($row['code'], $codes)` | 56.20 | 36.37 | 58.70 | 0.957 | 0.620 |
| fieldFound | `array_search($row['code'], $codes, true) !== false` | 57.21 | 39.95 | 76.52 | 0.748 | 0.522 |
| fieldMissing | `array_search($row['code'], $codes) === false` | 56.66 | 35.26 | 71.72 | 0.790 | 0.492 |
| fieldFirst | `array_search($row['code'], $codes, true) === 0` | 78.15 | 77.92 | 79.25 | 0.986 | 0.983 |
| fieldKey | `array_search($row['code'], $codeMap, true) === 'first'` | 83.07 | 83.87 | 82.21 | 1.010 | 1.020 |
| fieldKeyLoose | `array_search($row['code'], $codeMap) === 'first'` | 84.21 | 83.11 | 80.51 | 1.046 | 1.032 |
| fieldExists | `array_key_exists($row['code'], $codeSet)` | 35.55 | 37.83 | 40.87 | 0.870 | 0.926 |
| pathStrict | `in_array($row['meta']['role'], $roles, true)` | 82.06 | 53.41 | 64.44 | 1.273 | 0.829 |
| pathLoose | `in_array($row['meta']['role'], $roles)` | 83.80 | 55.29 | 65.95 | 1.271 | 0.838 |
| pathFound | `array_search($row['meta']['role'], $roles, true) !== false` | 79.32 | 52.72 | 116.23 | 0.682 | 0.454 |
| pathMissing | `array_search($row['meta']['role'], $roles) === false` | 87.69 | 53.88 | 92.68 | 0.946 | 0.581 |
| pathFirst | `array_search($row['meta']['role'], $roles, true) === 0` | 117.11 | 123.30 | 128.16 | 0.914 | 0.962 |
| pathKey | `array_search($row['meta']['role'], $roleMap, true) === 'first'` | 116.61 | 118.49 | 123.47 | 0.944 | 0.960 |
| pathKeyLoose | `array_search($row['meta']['role'], $roleMap) === 'first'` | 119.39 | 118.99 | 105.24 | 1.135 | 1.131 |
| pathExists | `array_key_exists($row['meta']['role'], $roleSet)` | 136.58 | 43.31 | 67.64 | 2.019 | 0.640 |
| optionalStrict | `in_array($row['alias'] ?? 'guest', $roles, true)` | 84.57 | 48.80 | 58.13 | 1.455 | 0.840 |
| optionalLoose | `in_array($row['alias'] ?? 'guest', $roles)` | 91.26 | 50.71 | 56.20 | 1.624 | 0.902 |
| optionalFound | `array_search($row['alias'] ?? 'guest', $roles, true) !== false` | 82.12 | 50.20 | 123.48 | 0.665 | 0.407 |
| optionalMissing | `array_search($row['alias'] ?? 'guest', $roles) === false` | 86.72 | 49.62 | 98.57 | 0.880 | 0.503 |
| optionalFirst | `array_search($row['alias'] ?? 'guest', $roles, true) === 0` | 116.79 | 118.72 | 128.08 | 0.912 | 0.927 |
| optionalKey | `array_search($row['alias'] ?? 'guest', $roleMap, true) === 'first'` | 116.97 | 122.82 | 129.84 | 0.901 | 0.946 |
| optionalKeyLoose | `array_search($row['alias'] ?? 'guest', $roleMap) === 'first'` | 120.15 | 127.31 | 111.86 | 1.074 | 1.138 |
| optionalExists | `array_key_exists($row['alias'] ?? 'guest', $roleSet)` | 121.72 | 45.08 | 59.15 | 2.058 | 0.762 |
