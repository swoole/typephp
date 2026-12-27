# Joining row fields into strings

Each case warms up for 500 batches, then measures one call that builds a
fresh output array for each batch of 64 records. The `list`, `index` and
`code` cases append strings or write by integer ID or string key. The
`nested` and `optional` cases append strings using a nested name or an
alias with a default. Every fifth alias is null. Timing includes input
construction, a count per batch and a CRC32 of the final JSON output.

The compiler recognizes short concatenations of literals and row fields
in loops. It probes plain arrays and checks that each field holds a string
or integer. Default trimming uses a byte range, and case conversions keep
their temporary strings alive until PHPX copies the parts into one result.
If a read might invoke PHP code or needs an unsupported conversion, the
original expression runs in its usual order.

The [runtime fixture](../../tests/compiler/operator/string-joins.phpt)
checks integer limits, embedded null bytes, UTF-8, type errors, shared
arrays, overloaded offsets and object conversion. The
[compiler test](../../phpunit/src/StringJoinTest.php) checks operand
capture and excludes dynamic keys, trim masks and computed defaults.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/string-joins/workload.php -O2 --job 1 --build-dir build/joins-before -o joins-before
php bin/tpc.php benchmark/string-joins/workload.php -O2 --job 1 --build-dir build/joins-after -o joins-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./joins-before ./joins-after --workload string-joins --rounds 15 --iterations 31250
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
ldd ./joins-before ./joins-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 15 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 0.998 for
`codePrefix`. The geometric mean of the time ratios changed from 1.208 to 0.711.

Of the previous 31 workloads, only [row-batches](../row-batches/batches.php)
changed its generated C++. In a nine-round check at 15,625 batches, all
24 cases stayed within 1.089 times Zend. Against the previous executable,
`tag` dropped from 49.22 to 34.49 ms, `label` from 65.19 to 42.66 ms, and
`format` from 87.67 to 50.30 ms.

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listPrefix | `$out[] = 'item:' . $row['name']` | 110.13 | 76.31 | 87.11 | 1.264 | 0.876 |
| listSuffix | `$out[] = $row['name'] . '.txt'` | 109.98 | 75.21 | 86.13 | 1.277 | 0.873 |
| listWrap | `$out[] = '[' . $row['name'] . ']'` | 120.66 | 74.93 | 129.65 | 0.931 | 0.578 |
| listPair | `$out[] = $row['code'] . ':' . $row['name']` | 139.67 | 108.82 | 147.41 | 0.947 | 0.738 |
| listId | `$out[] = $row['id'] . '-' . $row['name']` | 193.09 | 118.10 | 188.36 | 1.025 | 0.627 |
| listLower | `$out[] = 'user-' . strtolower($row['name'])` | 180.81 | 123.90 | 144.64 | 1.250 | 0.857 |
| listTrim | `$out[] = trim($row['name']) . '/' . $row['id']` | 337.90 | 119.51 | 233.37 | 1.448 | 0.512 |
| listLink | `$out[] = '/' . $row['code'] . '/' . $row['name']` | 146.25 | 102.17 | 188.21 | 0.777 | 0.543 |
| indexPrefix | `$out[$row['id']] = 'item:' . $row['name']` | 130.70 | 87.90 | 102.17 | 1.279 | 0.860 |
| indexSuffix | `$out[$row['id']] = $row['name'] . '.txt'` | 130.10 | 90.57 | 106.69 | 1.219 | 0.849 |
| indexWrap | `$out[$row['id']] = '[' . $row['name'] . ']'` | 131.49 | 89.86 | 146.74 | 0.896 | 0.612 |
| indexPair | `$out[$row['id']] = $row['code'] . ':' . $row['name']` | 154.31 | 116.61 | 161.02 | 0.958 | 0.724 |
| indexId | `$out[$row['id']] = $row['id'] . '-' . $row['name']` | 190.40 | 127.08 | 201.24 | 0.946 | 0.631 |
| indexLower | `$out[$row['id']] = 'user-' . strtolower($row['name'])` | 182.19 | 133.67 | 161.84 | 1.126 | 0.826 |
| indexTrim | `$out[$row['id']] = trim($row['name']) . '/' . $row['id']` | 325.20 | 131.93 | 254.33 | 1.279 | 0.519 |
| indexLink | `$out[$row['id']] = '/' . $row['code'] . '/' . $row['name']` | 158.43 | 107.36 | 199.68 | 0.793 | 0.538 |
| codePrefix | `$out[$row['code']] = 'item:' . $row['name']` | 145.48 | 123.65 | 123.89 | 1.174 | 0.998 |
| codeSuffix | `$out[$row['code']] = $row['name'] . '.txt'` | 145.28 | 121.35 | 123.69 | 1.175 | 0.981 |
| codeWrap | `$out[$row['code']] = '[' . $row['name'] . ']'` | 157.22 | 120.92 | 159.70 | 0.984 | 0.757 |
| codePair | `$out[$row['code']] = $row['code'] . ':' . $row['name']` | 168.86 | 146.48 | 175.33 | 0.963 | 0.835 |
| codeId | `$out[$row['code']] = $row['id'] . '-' . $row['name']` | 217.30 | 145.15 | 223.20 | 0.974 | 0.650 |
| codeLower | `$out[$row['code']] = 'user-' . strtolower($row['name'])` | 212.61 | 148.62 | 176.76 | 1.203 | 0.841 |
| codeTrim | `$out[$row['code']] = trim($row['name']) . '/' . $row['id']` | 352.06 | 152.65 | 278.63 | 1.264 | 0.548 |
| codeLink | `$out[$row['code']] = '/' . $row['code'] . '/' . $row['name']` | 181.22 | 134.10 | 214.08 | 0.846 | 0.626 |
| nestedPrefix | `$out[] = 'item:' . $row['meta']['name']` | 162.65 | 93.21 | 109.18 | 1.490 | 0.854 |
| nestedSuffix | `$out[] = $row['meta']['name'] . '.txt'` | 161.84 | 95.47 | 110.18 | 1.469 | 0.867 |
| nestedWrap | `$out[] = '[' . $row['meta']['name'] . ']'` | 236.64 | 92.60 | 150.47 | 1.573 | 0.615 |
| nestedPair | `$out[] = $row['code'] . ':' . $row['meta']['name']` | 267.61 | 124.32 | 173.75 | 1.540 | 0.716 |
| nestedId | `$out[] = $row['id'] . '-' . $row['meta']['name']` | 304.96 | 128.52 | 208.76 | 1.461 | 0.616 |
| nestedLower | `$out[] = 'user-' . strtolower($row['meta']['name'])` | 206.82 | 140.77 | 163.93 | 1.262 | 0.859 |
| nestedTrim | `$out[] = trim($row['meta']['name']) . '/' . $row['id']` | 357.43 | 140.28 | 257.11 | 1.390 | 0.546 |
| nestedLink | `$out[] = '/' . $row['code'] . '/' . $row['meta']['name']` | 280.35 | 126.39 | 212.39 | 1.320 | 0.595 |
| optionalPrefix | `$out[] = 'item:' . ($row['alias'] ?? '')` | 148.18 | 89.26 | 91.11 | 1.626 | 0.980 |
| optionalSuffix | `$out[] = ($row['alias'] ?? '') . '.txt'` | 151.01 | 90.38 | 95.51 | 1.581 | 0.946 |
| optionalWrap | `$out[] = '[' . ($row['alias'] ?? '') . ']'` | 219.35 | 91.13 | 136.39 | 1.608 | 0.668 |
| optionalPair | `$out[] = $row['code'] . ':' . ($row['alias'] ?? '')` | 250.57 | 118.86 | 158.57 | 1.580 | 0.750 |
| optionalId | `$out[] = $row['id'] . '-' . ($row['alias'] ?? '')` | 289.28 | 123.76 | 196.94 | 1.469 | 0.628 |
| optionalLower | `$out[] = 'user-' . strtolower(($row['alias'] ?? ''))` | 176.20 | 132.48 | 146.33 | 1.204 | 0.905 |
| optionalTrim | `$out[] = trim(($row['alias'] ?? '')) . '/' . $row['id']` | 330.39 | 126.37 | 242.87 | 1.360 | 0.520 |
| optionalLink | `$out[] = '/' . $row['code'] . '/' . ($row['alias'] ?? '')` | 271.48 | 114.18 | 194.05 | 1.399 | 0.588 |
