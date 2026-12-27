# Selecting columns by integer offset

These 40 cases use the same projections as the
[row benchmark](../row-projections/README.md) on positional inputs.
Columns 0, 1 and 2 hold the integer ID, string code and name. Column
3 contains a one-element list and column 4 contains the name or null.
Each case warms up for 500 batches. Timing includes input construction,
counting the outputs and a CRC32 of the last JSON-encoded result.

For a literal integer offset, the compiler can capture the column
directly in the output initializer. It uses the existing field reader
with an integer key and copies the selected value before reading the
next column. The reader handles string offsets and preserves PHP calls
on overloaded receivers. Computed indices and effectful defaults keep
the ordinary evaluation path.

The [runtime fixture](../../tests/compiler/operator/column-projections.phpt)
checks references, sparse integer keys, copy-on-write, binary strings,
overloaded offsets, exception ordering and missing columns. The
[compiler test](../../phpunit/src/ColumnProjectionTest.php) checks that
integer offsets are preserved and effectful reads stay on the normal
path.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/column-projections/workload.php -O2 --job 1 --build-dir build/colproj-before -o colproj-before
php bin/tpc.php benchmark/column-projections/workload.php -O2 --job 1 --build-dir build/colproj-after -o colproj-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./colproj-before ./colproj-after --workload column-projections --rounds 15 --iterations 31250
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
ldd ./colproj-before ./colproj-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 0 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.082 for
`codeFields`. The geometric mean of the time ratios changed from 1.102 to 0.838.

All 40 cases were faster than the baseline in this run. The nested
three-column list went from 216.95 to 117.00 ms. A preliminary
five-round screen at 6,350 batches showed seven baseline cases above
1.30 times Zend. None exceeded the limit in the longer run, so those
seven are excluded from the count of baseline violations.

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listPair | `$out[] = [$row[0], $row[2]]` | 130.90 | 89.29 | 129.45 | 1.011 | 0.690 |
| listRecord | `$out[] = ['id' => $row[0], 'name' => $row[2]]` | 125.78 | 124.94 | 144.03 | 0.873 | 0.867 |
| listTuple | `$out[] = [$row[0], $row[1], $row[2]]` | 160.77 | 107.19 | 153.32 | 1.049 | 0.699 |
| listFields | `$out[] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[2]]` | 173.07 | 163.35 | 177.18 | 0.977 | 0.922 |
| listDefault | `$out[] = [$row[2], $row[4] ?? 'unknown']` | 145.87 | 99.99 | 147.38 | 0.990 | 0.678 |
| listLabel | `$out[] = ['label' => $row[2], 'value' => $row[0]]` | 147.73 | 128.38 | 148.73 | 0.993 | 0.863 |
| listTrim | `$out[] = [$row[0], trim($row[2])]` | 216.59 | 143.21 | 172.86 | 1.253 | 0.828 |
| listLower | `$out[] = ['id' => $row[0], 'name' => strtolower($row[2])]` | 261.25 | 191.20 | 219.54 | 1.190 | 0.871 |
| indexPair | `$out[$row[0]] = [$row[0], $row[2]]` | 157.03 | 118.61 | 141.61 | 1.109 | 0.838 |
| indexRecord | `$out[$row[0]] = ['id' => $row[0], 'name' => $row[2]]` | 169.01 | 160.51 | 153.50 | 1.101 | 1.046 |
| indexTuple | `$out[$row[0]] = [$row[0], $row[1], $row[2]]` | 194.00 | 146.75 | 171.10 | 1.134 | 0.858 |
| indexFields | `$out[$row[0]] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[2]]` | 221.67 | 197.81 | 199.66 | 1.110 | 0.991 |
| indexDefault | `$out[$row[0]] = [$row[2], $row[4] ?? 'unknown']` | 177.03 | 136.35 | 157.68 | 1.123 | 0.865 |
| indexLabel | `$out[$row[0]] = ['label' => $row[2], 'value' => $row[0]]` | 174.12 | 165.45 | 161.31 | 1.079 | 1.026 |
| indexTrim | `$out[$row[0]] = [$row[0], trim($row[2])]` | 223.29 | 174.37 | 185.07 | 1.207 | 0.942 |
| indexLower | `$out[$row[0]] = ['id' => $row[0], 'name' => strtolower($row[2])]` | 245.69 | 231.82 | 243.00 | 1.011 | 0.954 |
| codePair | `$out[$row[1]] = [$row[0], $row[2]]` | 182.11 | 150.90 | 165.53 | 1.100 | 0.912 |
| codeRecord | `$out[$row[1]] = ['id' => $row[0], 'name' => $row[2]]` | 195.30 | 184.51 | 177.09 | 1.103 | 1.042 |
| codeTuple | `$out[$row[1]] = [$row[0], $row[1], $row[2]]` | 211.58 | 164.51 | 189.32 | 1.118 | 0.869 |
| codeFields | `$out[$row[1]] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[2]]` | 244.51 | 225.36 | 208.30 | 1.174 | 1.082 |
| codeDefault | `$out[$row[1]] = [$row[2], $row[4] ?? 'unknown']` | 195.30 | 153.00 | 175.33 | 1.114 | 0.873 |
| codeLabel | `$out[$row[1]] = ['label' => $row[2], 'value' => $row[0]]` | 199.10 | 183.98 | 179.73 | 1.108 | 1.024 |
| codeTrim | `$out[$row[1]] = [$row[0], trim($row[2])]` | 245.44 | 193.86 | 203.38 | 1.207 | 0.953 |
| codeLower | `$out[$row[1]] = ['id' => $row[0], 'name' => strtolower($row[2])]` | 289.18 | 260.38 | 255.30 | 1.133 | 1.020 |
| nestedPair | `$out[] = [$row[0], $row[3][0]]` | 171.17 | 106.07 | 141.69 | 1.208 | 0.749 |
| nestedRecord | `$out[] = ['id' => $row[0], 'name' => $row[3][0]]` | 170.53 | 139.42 | 166.47 | 1.024 | 0.838 |
| nestedTuple | `$out[] = [$row[0], $row[1], $row[3][0]]` | 216.95 | 117.00 | 167.43 | 1.296 | 0.699 |
| nestedFields | `$out[] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[3][0]]` | 227.92 | 168.54 | 196.32 | 1.161 | 0.859 |
| nestedDefault | `$out[] = [$row[3][0], $row[4] ?? 'unknown']` | 190.61 | 114.69 | 161.81 | 1.178 | 0.709 |
| nestedLabel | `$out[] = ['label' => $row[3][0], 'value' => $row[0]]` | 186.44 | 136.30 | 161.00 | 1.158 | 0.847 |
| nestedTrim | `$out[] = [$row[0], trim($row[3][0])]` | 231.01 | 143.48 | 199.23 | 1.160 | 0.720 |
| nestedLower | `$out[] = ['id' => $row[0], 'name' => strtolower($row[3][0])]` | 248.14 | 194.88 | 245.37 | 1.011 | 0.794 |
| optionalPair | `$out[] = [$row[0], $row[4] ?? '']` | 171.24 | 96.42 | 151.73 | 1.129 | 0.635 |
| optionalRecord | `$out[] = ['id' => $row[0], 'name' => $row[4] ?? '']` | 170.67 | 142.03 | 161.72 | 1.055 | 0.878 |
| optionalTuple | `$out[] = [$row[0], $row[1], $row[4] ?? '']` | 212.77 | 120.84 | 187.76 | 1.133 | 0.644 |
| optionalFields | `$out[] = ['id' => $row[0], 'code' => $row[1], 'name' => $row[4] ?? '']` | 227.25 | 173.96 | 204.38 | 1.112 | 0.851 |
| optionalDefault | `$out[] = [$row[4] ?? '', $row[4] ?? 'unknown']` | 178.93 | 104.86 | 161.50 | 1.108 | 0.649 |
| optionalLabel | `$out[] = ['label' => $row[4] ?? '', 'value' => $row[0]]` | 178.63 | 137.52 | 165.66 | 1.078 | 0.830 |
| optionalTrim | `$out[] = [$row[0], trim($row[4] ?? '')]` | 231.74 | 145.08 | 204.09 | 1.136 | 0.711 |
| optionalLower | `$out[] = ['id' => $row[0], 'name' => strtolower($row[4] ?? '')]` | 242.65 | 184.36 | 243.50 | 0.997 | 0.757 |
