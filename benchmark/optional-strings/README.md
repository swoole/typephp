# String functions on optional fields

Each timed call builds 64 records. The `note` field can be missing, null,
an empty string, the string `"0"`, or text containing mixed case, spaces
or delimiters. A loop evaluates the same expression for every record,
summing integer results. Each case warms up for 500 batches.

For a literal string default, the compiler can use the existing coalescing
read and pass the selected value to a string helper. The helper checks its
type before processing the bytes. For character scans, split counts and
lengths of transformed strings, a direct array lookup can avoid copying
the field. An overloaded offset or an unexpected type takes the ordinary
path. The [runtime test](../../tests/compiler/string/optional-strings.phpt)
checks binary strings, references, deferred defaults, ArrayAccess calls
and type errors against Zend PHP.

## Reproduce

Set `BASELINE` to a checkout of `9bcb0804`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/optional-strings/workload.php -O2 --job 1 --build-dir build/norm-before -o norm-before
php bin/tpc.php benchmark/optional-strings/workload.php -O2 --job 1 --build-dir build/norm-after -o norm-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./norm-before ./norm-after --workload optional-strings --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. The `length`, `numeric`,
`int` and `fallback` cases serve as controls. Results depend on the
input lengths, frequency of missing fields and host load.

Before the change, 16 of 48 cases exceeded the 1.30 threshold. All checksums
matched across the three engines. The highest optimized ratio was 0.827
for the `norm` case. The `fallback` control took 0.61 ms longer than before
and measured 0.709 times the Zend median.

| Case | Expression added to `$sum` | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| length | `strlen($row['note'] ?? '')` | 31.36 | 27.91 | 44.31 | 0.708 | 0.630 |
| trim | `strlen(trim($row['note'] ?? ''))` | 84.19 | 33.14 | 66.04 | 1.275 | 0.502 |
| left | `strlen(ltrim($row['note'] ?? ''))` | 87.89 | 32.10 | 70.83 | 1.241 | 0.453 |
| right | `strlen(rtrim($row['note'] ?? ''))` | 88.66 | 35.99 | 72.31 | 1.226 | 0.498 |
| mask | `strlen(trim($row['note'] ?? '', ' '))` | 96.41 | 41.03 | 74.86 | 1.288 | 0.548 |
| blank | `(int)(trim($row['note'] ?? '') === '')` | 95.97 | 38.02 | 89.80 | 1.069 | 0.423 |
| filled | `(int)(trim($row['note'] ?? '') !== '')` | 99.74 | 37.43 | 87.78 | 1.136 | 0.426 |
| clean | `(int)(trim($row['note'] ?? '') === 'Admin')` | 108.65 | 34.95 | 91.82 | 1.183 | 0.381 |
| lower | `strlen(strtolower($row['note'] ?? ''))` | 115.16 | 31.43 | 79.55 | 1.448 | 0.395 |
| upper | `strlen(strtoupper($row['note'] ?? ''))` | 122.33 | 31.57 | 87.92 | 1.391 | 0.359 |
| role | `(int)(strtolower($row['note'] ?? '') === 'admin')` | 122.91 | 39.00 | 103.72 | 1.185 | 0.376 |
| code | `(int)(strtoupper($row['note'] ?? '') === 'USER')` | 128.39 | 36.62 | 109.29 | 1.175 | 0.335 |
| prefix | `(int)str_starts_with($row['note'] ?? '', 'Ad')` | 93.99 | 45.52 | 76.97 | 1.221 | 0.591 |
| suffix | `(int)str_ends_with($row['note'] ?? '', 'er')` | 101.28 | 46.15 | 77.01 | 1.315 | 0.599 |
| contains | `(int)str_contains($row['note'] ?? '', 'mi')` | 100.66 | 48.57 | 88.28 | 1.140 | 0.550 |
| find | `(int)(strpos($row['note'] ?? '', 'mi') !== false)` | 122.79 | 49.38 | 92.35 | 1.330 | 0.535 |
| slice | `strlen(substr($row['note'] ?? '', 0, 3))` | 128.33 | 34.52 | 87.62 | 1.465 | 0.394 |
| tail | `strlen(substr($row['note'] ?? '', -4))` | 110.37 | 34.92 | 80.76 | 1.367 | 0.432 |
| cut | `strlen(substr($row['note'] ?? '', 2))` | 116.30 | 37.60 | 84.45 | 1.377 | 0.445 |
| ext | `(int)(substr($row['note'] ?? '', -4) === 'dmin')` | 122.86 | 42.50 | 107.10 | 1.147 | 0.397 |
| head | `(int)(substr($row['note'] ?? '', 0, 3) === 'Adm')` | 136.87 | 43.48 | 115.76 | 1.182 | 0.376 |
| middle | `(int)(substr($row['note'] ?? '', 3, 1) === 'i')` | 117.60 | 40.95 | 98.35 | 1.196 | 0.416 |
| last | `(int)(substr($row['note'] ?? '', -1) !== '/')` | 111.19 | 41.76 | 89.61 | 1.241 | 0.466 |
| compare | `(int)(strcasecmp($row['note'] ?? '', 'admin') === 0)` | 95.61 | 38.99 | 86.15 | 1.110 | 0.453 |
| numeric | `(int)is_numeric($row['note'] ?? '')` | 55.38 | 54.52 | 70.57 | 0.785 | 0.773 |
| pos | `(int)(strpos($row['note'] ?? '', 'Ad') === 0)` | 118.30 | 46.58 | 93.28 | 1.268 | 0.499 |
| int | `(int)($row['note'] ?? '')` | 46.75 | 44.89 | 61.00 | 0.766 | 0.736 |
| fallback | `strlen($row['note'] ?? 'none')` | 30.99 | 31.60 | 44.59 | 0.695 | 0.709 |
| defaulted | `strlen(trim($row['note'] ?? 'none'))` | 108.03 | 42.60 | 66.48 | 1.625 | 0.641 |
| test | `(int)str_starts_with($row['note'] ?? 'none', 'n')` | 93.00 | 47.14 | 73.19 | 1.271 | 0.644 |
| search | `(int)(stripos($row['note'] ?? '', 'ad') !== false)` | 128.40 | 59.02 | 102.89 | 1.248 | 0.574 |
| match | `(int)(strtolower($row['note'] ?? 'none') === 'none')` | 122.73 | 40.34 | 110.45 | 1.111 | 0.365 |
| equal | `(int)(strcmp($row['note'] ?? '', 'Admin') === 0)` | 94.54 | 41.85 | 89.65 | 1.055 | 0.467 |
| span | `strspn($row['note'] ?? '', 'abcde')` | 101.83 | 40.53 | 73.57 | 1.384 | 0.551 |
| skip | `strcspn($row['note'] ?? '', '- ')` | 109.01 | 45.18 | 73.10 | 1.491 | 0.618 |
| any | `(int)(strpbrk($row['note'] ?? '', '- ') !== false)` | 129.35 | 60.13 | 101.12 | 1.279 | 0.595 |
| part | `(int)(strstr($row['note'] ?? '', 'mi') !== false)` | 132.54 | 49.97 | 100.56 | 1.318 | 0.497 |
| reverse | `(int)(strrpos($row['note'] ?? '', '-') !== false)` | 113.89 | 49.01 | 91.98 | 1.238 | 0.533 |
| first | `(int)(strncmp($row['note'] ?? '', 'Ad', 2) === 0)` | 105.03 | 46.42 | 92.65 | 1.134 | 0.501 |
| nocase | `(int)(strncasecmp($row['note'] ?? '', 'ad', 2) === 0)` | 107.22 | 46.19 | 91.36 | 1.174 | 0.506 |
| count | `substr_count($row['note'] ?? '', '-')` | 100.48 | 46.93 | 66.92 | 1.501 | 0.701 |
| split | `count(explode('-', $row['note'] ?? ''))` | 176.35 | 55.44 | 125.65 | 1.404 | 0.441 |
| token | `strlen(explode('-', $row['note'] ?? '')[0])` | 227.50 | 41.73 | 134.44 | 1.692 | 0.310 |
| replace | `strlen(str_replace('-', '', $row['note'] ?? ''))` | 198.99 | 47.78 | 105.21 | 1.891 | 0.454 |
| strip | `strlen(rtrim($row['note'] ?? '', '0..9-'))` | 179.88 | 39.50 | 140.98 | 1.276 | 0.280 |
| norm | `(int)(strtolower(trim($row['note'] ?? '')) === 'admin')` | 149.73 | 107.36 | 129.86 | 1.153 | 0.827 |
| nonempty | `(int)(trim($row['note'] ?? '  ') !== '')` | 110.59 | 39.01 | 89.22 | 1.239 | 0.437 |
| leading | `strlen(ltrim($row['note'] ?? 'guest', ' a..z'))` | 165.22 | 41.93 | 124.64 | 1.326 | 0.336 |
