# Chained string operations on array fields

Each call builds 64 rows with a name and an optional note. The name can
include spaces, a mixed-case identifier, a file extension or an empty string.
The note can be missing or null. The setup assigns an array to the same
`$row` variable that the timed loop uses, so TypePHP infers array storage.
The first 40 cases add the expression to a total. The last eight count
rows matching the condition. Each case warms up for 500 batches.

For eligible calls the compiler reads the field once and keeps the start
and byte length of the selected range. Trimming and slicing apply in source
order. ASCII case changes preserve byte positions and default whitespace.
A literal search can therefore compare bytes case-insensitively when the
needle already has the requested case. The ordinary expression handles
non-string values, callbacks and exceptional inputs.

The [runtime test](../../tests/compiler/string/string-chains.phpt) also uses
mixed rows, overloaded offsets, references, negative bounds, embedded nulls,
non-ASCII data and strict type errors. The [code generation test](../../phpunit/src/StringChainTest.php)
covers mixed and array storage, dynamic operands and incompatible needles.

## Reproduce

Set `BASELINE` to a checkout of `edb079b0`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/string-chains/workload.php -O2 --job 1 --build-dir build/chains-before -o chains-before
php bin/tpc.php benchmark/string-chains/workload.php -O2 --job 1 --build-dir build/chains-after -o chains-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./chains-before ./chains-after --workload string-chains --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, expression shape and host load.

Before the change, 33 of 48 cases exceeded the 1.30 threshold. All checksums
matched across the three engines. The highest optimized ratio was 0.949
for the `count` case.

As a separate check, renaming the setup variable to `$record` while keeping
`foreach ($rows as $row)` produced mixed storage. Across seven rounds of
10,000 batches, the optimized binary matched all 48 Zend checksums. The
largest ratio of medians was 0.795 for `count`. The table below reports the
original array-storage workload.

| Case | Expression or condition | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| trim | `strlen(trim($row['name']))` | 99.87 | 48.19 | 58.37 | 1.711 | 0.826 |
| lower | `strlen(strtolower($row['name']))` | 115.26 | 37.73 | 81.12 | 1.421 | 0.465 |
| upper | `strlen(strtoupper($row['name']))` | 120.13 | 35.72 | 81.37 | 1.476 | 0.439 |
| lowerTrim | `strlen(strtolower(trim($row['name'])))` | 164.75 | 47.52 | 104.80 | 1.572 | 0.453 |
| upperTrim | `strlen(strtoupper(trim($row['name'])))` | 170.26 | 50.40 | 113.41 | 1.501 | 0.444 |
| trimLower | `strlen(trim(strtolower($row['name'])))` | 166.01 | 51.63 | 108.52 | 1.530 | 0.476 |
| trimUpper | `strlen(trim(strtoupper($row['name'])))` | 165.14 | 52.47 | 113.45 | 1.456 | 0.463 |
| left | `strlen(strtolower(ltrim($row['name'])))` | 170.00 | 48.27 | 115.32 | 1.474 | 0.419 |
| right | `strlen(strtoupper(rtrim($row['name'])))` | 178.11 | 51.64 | 112.18 | 1.588 | 0.460 |
| both | `strlen(ltrim(rtrim($row['name'])))` | 151.26 | 55.26 | 105.44 | 1.435 | 0.524 |
| ucfirst | `strlen(ucfirst($row['name']))` | 120.95 | 35.55 | 71.26 | 1.697 | 0.499 |
| lcfirst | `strlen(lcfirst($row['name']))` | 108.63 | 37.49 | 67.38 | 1.612 | 0.556 |
| title | `strlen(ucfirst(strtolower(trim($row['name']))))` | 218.36 | 72.64 | 154.39 | 1.414 | 0.471 |
| firstTrim | `strlen(trim(ucfirst($row['name'])))` | 155.71 | 54.20 | 90.32 | 1.724 | 0.600 |
| optional | `strlen(strtolower(trim($row['note'] ?? '')))` | 192.39 | 58.84 | 123.43 | 1.559 | 0.477 |
| slice | `strlen(substr($row['name'], 1, 5))` | 144.84 | 47.69 | 85.10 | 1.702 | 0.560 |
| sliceLower | `strlen(strtolower(substr($row['name'], 1, 5)))` | 197.52 | 44.92 | 132.58 | 1.490 | 0.339 |
| trimSlice | `strlen(trim(substr($row['name'], 1, 5)))` | 177.46 | 57.23 | 110.58 | 1.605 | 0.518 |
| sliceTrim | `strlen(substr(trim($row['name']), 0, 5))` | 173.46 | 55.30 | 104.61 | 1.658 | 0.529 |
| suffix | `strlen(substr(strtolower(trim($row['name'])), -3))` | 233.71 | 71.56 | 166.07 | 1.407 | 0.431 |
| clean | `strlen(substr(trim($row['name']), 1, -1))` | 176.92 | 57.95 | 117.32 | 1.508 | 0.494 |
| start | `(int)str_starts_with(trim($row['name']), 'Admin')` | 135.33 | 66.32 | 107.96 | 1.253 | 0.614 |
| end | `(int)str_ends_with(trim($row['name']), '.txt')` | 132.84 | 71.25 | 104.43 | 1.272 | 0.682 |
| has | `(int)str_contains(trim($row['name']), 'dm')` | 139.95 | 71.12 | 114.91 | 1.218 | 0.619 |
| lowerStart | `(int)str_starts_with(strtolower($row['name']), 'admin')` | 140.27 | 53.13 | 121.58 | 1.154 | 0.437 |
| upperEnd | `(int)str_ends_with(strtoupper($row['name']), 'TXT')` | 142.00 | 58.48 | 125.54 | 1.131 | 0.466 |
| lowerHas | `(int)str_contains(strtolower($row['name']), 'id')` | 158.60 | 70.03 | 134.15 | 1.182 | 0.522 |
| normStart | `(int)str_starts_with(strtolower(trim($row['name'])), 'admin')` | 182.92 | 61.80 | 155.59 | 1.176 | 0.397 |
| normEnd | `(int)str_ends_with(strtoupper(trim($row['name'])), 'TXT')` | 185.50 | 66.25 | 156.24 | 1.187 | 0.424 |
| normHas | `(int)str_contains(strtolower(trim($row['name'])), 'user')` | 203.84 | 86.49 | 157.71 | 1.293 | 0.548 |
| search | `(int)(strpos(trim($row['name']), 'id') !== false)` | 181.32 | 72.42 | 124.84 | 1.452 | 0.580 |
| prefix | `(int)(strpos(strtolower(trim($row['name'])), 'user') === 0)` | 234.81 | 81.59 | 169.98 | 1.381 | 0.480 |
| optionalHas | `(int)str_contains(strtolower(trim($row['note'] ?? '')), 'id')` | 216.38 | 98.88 | 169.50 | 1.277 | 0.583 |
| optionalEnd | `(int)str_ends_with(trim($row['note'] ?? ''), '.txt')` | 154.28 | 73.34 | 114.50 | 1.347 | 0.641 |
| piece | `(int)str_contains(substr($row['name'], 1, 5), 'd')` | 174.77 | 63.32 | 135.66 | 1.288 | 0.467 |
| clip | `(int)str_starts_with(substr($row['name'], 1), 'A')` | 145.78 | 56.77 | 120.93 | 1.206 | 0.469 |
| compare | `(int)(strcasecmp(trim($row['name']), 'admin') === 0)` | 139.22 | 62.84 | 109.56 | 1.271 | 0.574 |
| compareCase | `(int)(strcmp(strtolower(trim($row['name'])), 'admin') === 0)` | 183.08 | 80.35 | 163.92 | 1.117 | 0.490 |
| split | `count(explode('-', trim($row['name'])))` | 197.75 | 103.80 | 188.46 | 1.049 | 0.551 |
| count | `substr_count(trim($row['name']), '-')` | 186.02 | 81.73 | 86.08 | 2.161 | 0.949 |
| blank | `if (trim($row['name']) === '')` | 122.32 | 57.08 | 67.42 | 1.814 | 0.847 |
| admin | `if (strtolower(trim($row['name'])) === 'admin')` | 175.83 | 62.40 | 113.56 | 1.548 | 0.549 |
| user | `if (strtoupper(trim($row['name'])) !== 'USER')` | 173.59 | 59.04 | 119.96 | 1.447 | 0.492 |
| notEmpty | `if (strtolower(trim($row['name'])) !== '')` | 177.35 | 50.44 | 119.91 | 1.479 | 0.421 |
| optionalEq | `if (strtolower(trim($row['note'] ?? '')) === 'admin')` | 195.84 | 75.54 | 126.01 | 1.554 | 0.599 |
| ext | `if (strtolower(substr($row['name'], -4)) === '.txt')` | 199.87 | 59.80 | 132.96 | 1.503 | 0.450 |
| role | `if (substr(strtolower(trim($row['name'])), 0, 4) === 'user')` | 244.43 | 83.91 | 166.21 | 1.471 | 0.505 |
| category | `if (trim(strtolower($row['name'])) === 'guest')` | 216.56 | 61.28 | 114.03 | 1.899 | 0.537 |
