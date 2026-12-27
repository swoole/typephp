# Projecting row fields into arrays

The 40 cases build lists or records with two or three fields. The
`list`, `index` and `code` groups append rows or write them by integer ID
or string key. The `nested` and `optional` groups read a nested field
or a nullable field with a literal default. Inputs include empty
padding, spaces, a tab and mixed case. Each case warms up for 500
batches. Timing includes building the input, counting each output
batch and computing a CRC32 of the last JSON-encoded result.

Inside a loop, field reads can include nested dimensions, literal
defaults and single-argument trim or case conversions. Each call
finishes before the next field is read. For short lists made entirely
of owned field snapshots, the compiler moves the values into a fresh
packed array after the last read succeeds. If a read throws, the
completed snapshots are released. String-keyed records retain the
existing key and value capture machinery.

The [runtime fixture](../../tests/compiler/operator/row-projections.phpt)
checks references, overloaded offsets, nested copy-on-write, binary
strings, missing fields and exceptions. The
[compiler test](../../phpunit/src/RowProjectionTest.php) checks the
packed transfer and excludes computed defaults, custom trim masks
and unpacking.

## Reproduce

Set `BASELINE` to a checkout of `095a7359`. Use the same optimized PHPX for
both compilers and follow the serial build and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-projections/workload.php -O2 --job 1 --build-dir build/project-before -o project-before
php bin/tpc.php benchmark/row-projections/workload.php -O2 --job 1 --build-dir build/project-after -o project-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./project-before ./project-after --workload row-projections --rounds 15 --iterations 31250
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
ldd ./project-before ./project-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
key types, expression shape and host load.

Before the change, 1 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.179 for
`indexFields`. The geometric mean of the time ratios changed from 1.082 to 0.916.

The nested three-field list dropped from 283.53 to 163.92 ms. Eight
cases took longer than the baseline. The largest increase was 14.8%
for `listFields`, which still finished within the limit.

Of 35 earlier benchmark sources, only `row-batches` produced different
C++ in this step. An initial nine-round run showed an 18.6% slowdown
on `tuple` and a 28.8% slowdown on the unchanged `index` path. With
the same binaries over 15 rounds of 31,250 batches, `tuple` went from
118.44 to 111.49 ms and `index` went from 58.49 to 59.74 ms. All 24
cases matched checksums. The highest optimized ratio in the longer
run was 1.086 for `subtotal`.

| Case | Update | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| listPair | `$out[] = [$row['id'], $row['name']]` | 124.11 | 115.76 | 145.45 | 0.853 | 0.796 |
| listRecord | `$out[] = ['id' => $row['id'], 'name' => $row['name']]` | 148.86 | 153.84 | 169.40 | 0.879 | 0.908 |
| listTuple | `$out[] = [$row['id'], $row['code'], $row['name']]` | 152.84 | 151.88 | 191.89 | 0.796 | 0.791 |
| listFields | `$out[] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name']]` | 196.25 | 225.34 | 226.02 | 0.868 | 0.997 |
| listDefault | `$out[] = [$row['name'], $row['alias'] ?? 'unknown']` | 190.73 | 135.80 | 160.79 | 1.186 | 0.845 |
| listLabel | `$out[] = ['label' => $row['name'], 'value' => $row['id']]` | 155.45 | 167.01 | 174.33 | 0.892 | 0.958 |
| listTrim | `$out[] = [$row['id'], trim($row['name'])]` | 242.84 | 173.25 | 195.04 | 1.245 | 0.888 |
| listLower | `$out[] = ['id' => $row['id'], 'name' => strtolower($row['name'])]` | 267.30 | 227.84 | 243.63 | 1.097 | 0.935 |
| indexPair | `$out[$row['id']] = [$row['id'], $row['name']]` | 162.69 | 149.86 | 165.42 | 0.984 | 0.906 |
| indexRecord | `$out[$row['id']] = ['id' => $row['id'], 'name' => $row['name']]` | 184.94 | 191.03 | 185.92 | 0.995 | 1.027 |
| indexTuple | `$out[$row['id']] = [$row['id'], $row['code'], $row['name']]` | 195.46 | 183.24 | 204.34 | 0.957 | 0.897 |
| indexFields | `$out[$row['id']] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name']]` | 236.32 | 262.02 | 222.33 | 1.063 | 1.179 |
| indexDefault | `$out[$row['id']] = [$row['name'], $row['alias'] ?? 'unknown']` | 197.67 | 164.99 | 175.92 | 1.124 | 0.938 |
| indexLabel | `$out[$row['id']] = ['label' => $row['name'], 'value' => $row['id']]` | 181.15 | 200.38 | 182.25 | 0.994 | 1.099 |
| indexTrim | `$out[$row['id']] = [$row['id'], trim($row['name'])]` | 238.46 | 200.03 | 210.61 | 1.132 | 0.950 |
| indexLower | `$out[$row['id']] = ['id' => $row['id'], 'name' => strtolower($row['name'])]` | 281.71 | 258.94 | 265.02 | 1.063 | 0.977 |
| codePair | `$out[$row['code']] = [$row['id'], $row['name']]` | 189.59 | 171.90 | 190.81 | 0.994 | 0.901 |
| codeRecord | `$out[$row['code']] = ['id' => $row['id'], 'name' => $row['name']]` | 218.55 | 216.86 | 213.53 | 1.024 | 1.016 |
| codeTuple | `$out[$row['code']] = [$row['id'], $row['code'], $row['name']]` | 237.18 | 205.91 | 236.06 | 1.005 | 0.872 |
| codeFields | `$out[$row['code']] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name']]` | 263.85 | 272.41 | 259.46 | 1.017 | 1.050 |
| codeDefault | `$out[$row['code']] = [$row['name'], $row['alias'] ?? 'unknown']` | 223.38 | 178.13 | 207.79 | 1.075 | 0.857 |
| codeLabel | `$out[$row['code']] = ['label' => $row['name'], 'value' => $row['id']]` | 205.77 | 218.72 | 216.22 | 0.952 | 1.012 |
| codeTrim | `$out[$row['code']] = [$row['id'], trim($row['name'])]` | 284.90 | 215.71 | 232.38 | 1.226 | 0.928 |
| codeLower | `$out[$row['code']] = ['id' => $row['id'], 'name' => strtolower($row['name'])]` | 321.16 | 293.69 | 294.20 | 1.092 | 0.998 |
| nestedPair | `$out[] = [$row['id'], $row['meta']['name']]` | 215.72 | 140.70 | 172.87 | 1.248 | 0.814 |
| nestedRecord | `$out[] = ['id' => $row['id'], 'name' => $row['meta']['name']]` | 220.69 | 182.50 | 186.07 | 1.186 | 0.981 |
| nestedTuple | `$out[] = [$row['id'], $row['code'], $row['meta']['name']]` | 283.53 | 163.92 | 200.42 | 1.415 | 0.818 |
| nestedFields | `$out[] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['meta']['name']]` | 288.65 | 229.75 | 230.53 | 1.252 | 0.997 |
| nestedDefault | `$out[] = [$row['meta']['name'], $row['alias'] ?? 'unknown']` | 233.14 | 143.77 | 185.68 | 1.256 | 0.774 |
| nestedLabel | `$out[] = ['label' => $row['meta']['name'], 'value' => $row['id']]` | 230.30 | 179.20 | 190.89 | 1.206 | 0.939 |
| nestedTrim | `$out[] = [$row['id'], trim($row['meta']['name'])]` | 281.70 | 200.99 | 226.58 | 1.243 | 0.887 |
| nestedLower | `$out[] = ['id' => $row['id'], 'name' => strtolower($row['meta']['name'])]` | 308.88 | 237.95 | 275.88 | 1.120 | 0.863 |
| optionalPair | `$out[] = [$row['id'], $row['alias'] ?? '']` | 195.77 | 123.76 | 164.60 | 1.189 | 0.752 |
| optionalRecord | `$out[] = ['id' => $row['id'], 'name' => $row['alias'] ?? '']` | 189.60 | 170.40 | 182.15 | 1.041 | 0.935 |
| optionalTuple | `$out[] = [$row['id'], $row['code'], $row['alias'] ?? '']` | 252.45 | 172.50 | 202.61 | 1.246 | 0.851 |
| optionalFields | `$out[] = ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['alias'] ?? '']` | 257.11 | 248.80 | 219.05 | 1.174 | 1.136 |
| optionalDefault | `$out[] = [$row['alias'] ?? '', $row['alias'] ?? 'unknown']` | 198.51 | 129.57 | 166.36 | 1.193 | 0.779 |
| optionalLabel | `$out[] = ['label' => $row['alias'] ?? '', 'value' => $row['id']]` | 198.57 | 170.68 | 177.94 | 1.116 | 0.959 |
| optionalTrim | `$out[] = [$row['id'], trim($row['alias'] ?? '')]` | 244.20 | 162.85 | 207.04 | 1.179 | 0.787 |
| optionalLower | `$out[] = ['id' => $row['id'], 'name' => strtolower($row['alias'] ?? '')]` | 259.56 | 212.23 | 253.33 | 1.025 | 0.838 |
