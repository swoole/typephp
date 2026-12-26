# String fields in array records

Each case creates 64 records with a numeric ID and a name. Eight short
names cover punctuation, digits, spaces, mixed case, missing separators
and different lengths. The compiler sees a mixed foreach variable.
The `index` case uses a local offset of 2. Each case warms up for 500
batches, then times the array setup and repeated passes.

The [runtime test](../../tests/compiler/string/text-fields.phpt) also exercises
empty and missing fields, NUL and high bytes, references, array offsets,
overloaded reads, invalid arguments and multi-byte delimiters.

## Reproduce

Set `BASELINE` to a checkout of `54abb4a8`. Use the same optimized PHPX for
both compilers and apply the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/text-fields/workload.php -O2 --job 1 --build-dir build/txt-before -o txt-before
php bin/tpc.php benchmark/text-fields/workload.php -O2 --job 1 --build-dir build/txt-after -o txt-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./txt-before ./txt-after --workload text-fields --rounds 15 --iterations 31250
```

Choose an available CPU or omit `taskset`. Each round processes 31,250
batches (two million records per case). The runner rotates the three
engines, checks each integer sum and fails if any optimized median is
above 1.30 times the corresponding Zend median.

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
field types, string lengths, match positions and host load.

| Case | Expression added to `$sum` | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| first | `(int)($row['name'][0] === 'I')` | 56.92 | 21.48 | 77.76 | 0.732 | 0.276 |
| end | `(int)($row['name'][-1] === 'v')` | 98.96 | 27.04 | 83.65 | 1.183 | 0.323 |
| byte | `ord($row['name'][0])` | 80.15 | 25.26 | 65.98 | 1.215 | 0.383 |
| compare | `(int)(strcmp($row['name'], '123') === 0)` | 84.06 | 42.22 | 93.10 | 0.903 | 0.453 |
| nocase | `(int)(strcasecmp($row['name'], 'ID-123.csv') === 0)` | 88.03 | 37.93 | 87.72 | 1.004 | 0.432 |
| parts | `count(explode('-', $row['name']))` | 204.35 | 64.47 | 181.67 | 1.125 | 0.355 |
| lastbyte | `ord($row['name'][-1])` | 102.38 | 27.47 | 65.38 | 1.566 | 0.420 |
| pair | `ord($row['name'][0]) + ord($row['name'][1])` | 173.68 | 46.46 | 111.63 | 1.556 | 0.416 |
| has | `(int)isset($row['name'][3])` | 185.46 | 23.96 | 73.57 | 2.521 | 0.326 |
| tail | `(int)isset($row['name'][-1])` | 177.93 | 24.82 | 65.37 | 2.722 | 0.380 |
| empty | `(int)empty($row['name'][4])` | 202.21 | 31.41 | 75.70 | 2.671 | 0.415 |
| fallback | `strlen($row['name'][5] ?? '')` | 239.35 | 22.38 | 65.28 | 3.667 | 0.343 |
| code | `(int)(($row['name'][6] ?? '') === '.')` | 217.07 | 77.12 | 89.19 | 2.434 | 0.865 |
| head | `strlen(explode('-', $row['name'])[0])` | 181.80 | 49.22 | 206.85 | 0.879 | 0.238 |
| split | `count(explode('-', $row['name'], 2))` | 235.34 | 58.94 | 188.31 | 1.250 | 0.313 |
| column | `strlen(explode('-', $row['name'], 2)[1] ?? '')` | 355.96 | 69.00 | 214.92 | 1.656 | 0.321 |
| span | `strspn($row['name'], '0123456789')` | 129.69 | 45.58 | 90.25 | 1.437 | 0.505 |
| skip | `strcspn($row['name'], '-.')` | 123.09 | 64.37 | 81.06 | 1.518 | 0.794 |
| prefix2 | `(int)(strncmp($row['name'], 'ID', 2) === 0)` | 67.17 | 60.45 | 106.73 | 0.629 | 0.566 |
| find | `(int)(strpbrk($row['name'], '-.') !== false)` | 152.72 | 77.14 | 106.73 | 1.431 | 0.723 |
| index | `(int)isset($row['name'][$offset])` | 184.02 | 23.87 | 71.83 | 2.562 | 0.332 |
| blank | `(int)empty($row['name'][-1])` | 225.99 | 27.47 | 72.97 | 3.097 | 0.376 |
| defaulted | `strlen($row['name'][6] ?? 'na')` | 254.44 | 22.34 | 70.53 | 3.607 | 0.317 |
| present | `(int)(($row['name'][5] ?? '') !== '')` | 230.90 | 77.61 | 98.31 | 2.349 | 0.789 |

Before optimization, 15 cases exceeded the threshold. All 24 optimized
medians fell below the corresponding Zend medians. The `prefix2` case
uses an existing prefix comparison optimization and serves as a control.
