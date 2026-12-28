# Regular expression checks and capture groups in loops

These 40 loops use literal patterns to recognize numeric IDs, slugs,
email domains, URL paths, file extensions, locales, tags and Unicode
words. Inputs include direct and nested fields, missing keys and null
values with an empty string default. Each group checks positive and
negative conditions, strict equality with 1, accumulating match counts
with an output array, and reading the byte length of the first capture.

Each batch visits 64 rows. After warming up for 128 batches, the timer
covers the loops and the checksum is the sum of the selected results.
The [runtime test](../../tests/compiler/operator/row-regex.phpt) also
checks the actual match arrays, shared references, diagnostics, invalid
UTF-8, PCRE error state and the order of ArrayAccess calls. The
[compiler test](../../phpunit/src/RowRegexTest.php) checks code generation
for ordinary and optional fields and exclusions for computed inputs.

## Implementation

The compiler probes literal offsets on plain local rows. It copies the
subject before the output can change. A failed probe reads the input
through Zend using the normal or null-coalescing access mode. The compiler
uses PHPX's existing PCRE helper for eligible calls with a local output.
The integer accumulator can consume its owned result directly. The length
helper can read a string capture through a local reference and takes a
snapshot before falling back to conversions.

The PHPX change in `src/typephp/typephp_call.cc` is needed for the measured
performance. A failed match can leave an empty array without packed storage.
In `plainMatchOutput`, an array with zero elements is safe to replace.
The reference ownership and type-source checks still run. Nonempty arrays
retain the existing layout, size and element checks. No compiled regular
expression pointer survives a call. The normal PHP call still handles
cache misses and unsupported operands.

## Reproduce

Set `BASELINE` to a checkout of `fad5ae50`. Use the same optimized PHPX
with the empty-output change for both programs. Follow the serial build
and memory controls in AGENTS.md.

```sh
php "$BASELINE/bin/tpc.php" benchmark/row-regex/workload.php -O2 --job 1 --build-dir build/regex-before -o regex-before
php bin/tpc.php benchmark/row-regex/workload.php -O2 --job 1 --build-dir build/regex-after -o regex-after
taskset -c 2 python3 benchmark/array-hotpaths/compare.py ./regex-before ./regex-after --workload row-regex --rounds 15 --iterations 15625
```

Choose an available CPU or omit `taskset`. Each round processes 15,625
batches (1,000,000 input rows per case). The runner rotates all three
engines, compares checksums and fails if any optimized median exceeds
1.30 times the corresponding Zend median.

## Build checks

For the local run, the CLI reported `PHP_DEBUG=0` and `Debug Build => no`.
The matching PHP 8.5 package's `php-config8.5` records `-g -O2` for C and
C++. The `-g` option requests symbols. The installed SDK defines
`ZEND_DEBUG` as 0. Both benchmark executables resolved the same
`libphp.so` and `libphpx.so` with `ldd`.

The PHPX CMake build used Release. The original 61 compile commands and
the incremental rebuild of `typephp_call.cc` used `-O2 -DNDEBUG`.
Each TypePHP build emitted six `g++ -c`
commands with `-O2`, no debug flag and no overriding optimization level.
The PHP compiler driver only builds the executables. Timing takes place
inside each workload.

```sh
php -n -r 'var_dump(PHP_DEBUG, PHP_VERSION);'
php -n -i | grep 'Debug Build'
php-config --configure-options
ldd ./regex-before ./regex-after
```

## Local results

WSL2 x86-64, i7-7700HQ, PHP 8.5.13 NTS with CLI OPcache enabled and JIT
disabled, GCC 13.3, TypePHP and PHPX at `-O2` without LTO. Times are
medians in milliseconds. Ratios use unrounded times. Results depend on
input data, loop body and host load.

At baseline `fad5ae50`, 15 of 40 cases exceeded 1.30 times the Zend median.
All checksums matched. The highest optimized ratio was 1.226 for
`miss_tag`. The geometric mean of the time ratios changed from 1.247 to 1.079.

For the 16 cases with a matches array, the largest ratio was 1.135.
The geometric mean of optimized time divided by baseline time was 0.711
for accumulating matches and 0.619 for reading the first capture length.
Seven of 40 optimized medians beat Zend. Compared with the older TypePHP
binary, 19 medians increased. These were all two-argument calls. The
largest increase was 12.3% for `strict_domain`.

An earlier implementation used the same input snapshot for calls without
an output array. Its 15-round run had one median above the limit,
`miss_tag` at 1.410. The final version uses the existing two-argument
path. The results below include all 15 rounds measured after this change.

Of 600 same-round comparisons, 65 exceeded 1.30. The largest ratio was
4.464 for `if_locale` in round 7. No case exceeded the threshold in a
majority of rounds. The maximum median of paired ratios was 1.194.

Five additional rounds alternated only the optimized executable and
Zend on the same CPU with 15,625 batches. All checksums matched. The
highest ratio of medians was 1.207 for `if_tag`. Of 200 individual
comparisons 11 exceeded 1.30, with a maximum of 1.687 for `strict_domain`.
These separate rounds are excluded from the 15-round table.

The initial five-round screen used 1,536 batches with the compiler
immediately before this change. Of the 16 cases with a matches array,
15 exceeded 1.30 and their highest ratio was 1.654. Two further screens
used seven rounds of 3,072 batches and the same optimized TypePHP binary.
With the earlier PHPX library five of those 16 cases still exceeded 1.30.
After rebuilding the PHPX helper none did. Their geometric mean went
from 1.235 to 0.988. The table below is the separate 15-round comparison
against `fad5ae50` using the updated PHPX library for both executables.

The main C++ files generated for 85 earlier workloads were byte-identical
to those from the previous compiler. This comparison covers code
generation. The earlier timings predate the PHPX change.

| Case | Loop expression | Before ms | After ms | Zend ms | Before / Zend | After / Zend |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| if_digits | `if (preg_match('~^([0-9]+)$~', $r['code'])) { ++$sum; }` | 84.70 | 90.47 | 78.43 | 1.080 | 1.153 |
| miss_digits | `if (!preg_match('~^([0-9]+)$~', $r['code'])) { ++$sum; }` | 87.46 | 93.31 | 76.16 | 1.148 | 1.225 |
| strict_digits | `$sum += (int) (preg_match('~^([0-9]+)$~', $r['code']) === 1);` | 88.75 | 96.10 | 89.36 | 0.993 | 1.075 |
| match_digits | `$sum += preg_match('~^([0-9]+)$~', $r['code'], $matches);` | 188.11 | 152.01 | 133.89 | 1.405 | 1.135 |
| extract_digits | `if (preg_match('~^([0-9]+)$~', $r['code'], $matches)) { $sum += strlen($matches[1]); }` | 231.49 | 149.28 | 143.11 | 1.618 | 1.043 |
| if_slug | `if (preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'])) { ++$sum; }` | 91.61 | 98.80 | 84.15 | 1.089 | 1.174 |
| miss_slug | `if (!preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'])) { ++$sum; }` | 93.14 | 101.09 | 84.42 | 1.103 | 1.197 |
| strict_slug | `$sum += (int) (preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug']) === 1);` | 96.92 | 106.63 | 96.18 | 1.008 | 1.109 |
| match_slug | `$sum += preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'], $matches);` | 207.03 | 146.91 | 139.57 | 1.483 | 1.053 |
| extract_slug | `if (preg_match('~^([a-z]+)-[0-9]+$~i', $r['slug'], $matches)) { $sum += strlen($matches[1]); }` | 238.50 | 158.85 | 154.46 | 1.544 | 1.028 |
| if_domain | `if (preg_match('~@([^@ ]+)$~', $r['email'])) { ++$sum; }` | 94.87 | 97.12 | 89.72 | 1.057 | 1.083 |
| miss_domain | `if (!preg_match('~@([^@ ]+)$~', $r['email'])) { ++$sum; }` | 95.68 | 97.55 | 86.50 | 1.106 | 1.128 |
| strict_domain | `$sum += (int) (preg_match('~@([^@ ]+)$~', $r['email']) === 1);` | 100.07 | 112.34 | 101.97 | 0.981 | 1.102 |
| match_domain | `$sum += preg_match('~@([^@ ]+)$~', $r['email'], $matches);` | 203.33 | 163.10 | 156.96 | 1.295 | 1.039 |
| extract_domain | `if (preg_match('~@([^@ ]+)$~', $r['email'], $matches)) { $sum += strlen($matches[1]); }` | 259.53 | 167.69 | 172.62 | 1.503 | 0.971 |
| if_route | `if (preg_match('~^/api/([a-z]+)/~', $r['meta']['path'])) { ++$sum; }` | 110.86 | 111.36 | 96.80 | 1.145 | 1.150 |
| miss_route | `if (!preg_match('~^/api/([a-z]+)/~', $r['meta']['path'])) { ++$sum; }` | 105.81 | 107.71 | 94.11 | 1.124 | 1.145 |
| strict_route | `$sum += (int) (preg_match('~^/api/([a-z]+)/~', $r['meta']['path']) === 1);` | 112.96 | 117.39 | 110.07 | 1.026 | 1.066 |
| match_route | `$sum += preg_match('~^/api/([a-z]+)/~', $r['meta']['path'], $matches);` | 196.87 | 129.83 | 128.59 | 1.531 | 1.010 |
| extract_route | `if (preg_match('~^/api/([a-z]+)/~', $r['meta']['path'], $matches)) { $sum += strlen($matches[1]); }` | 224.13 | 134.06 | 135.34 | 1.656 | 0.991 |
| if_ext | `if (preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'])) { ++$sum; }` | 110.95 | 106.89 | 99.67 | 1.113 | 1.072 |
| miss_ext | `if (!preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'])) { ++$sum; }` | 106.50 | 106.19 | 96.57 | 1.103 | 1.100 |
| strict_ext | `$sum += (int) (preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file']) === 1);` | 110.20 | 112.54 | 107.74 | 1.023 | 1.045 |
| match_ext | `$sum += preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'], $matches);` | 211.43 | 152.60 | 146.69 | 1.441 | 1.040 |
| extract_ext | `if (preg_match('~[.]([a-z0-9]+)$~i', $r['meta']['file'], $matches)) { $sum += strlen($matches[1]); }` | 239.56 | 157.98 | 152.86 | 1.567 | 1.033 |
| if_locale | `if (preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '')) { ++$sum; }` | 83.38 | 86.10 | 77.55 | 1.075 | 1.110 |
| miss_locale | `if (!preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '')) { ++$sum; }` | 88.88 | 89.84 | 76.77 | 1.158 | 1.170 |
| strict_locale | `$sum += (int) (preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '') === 1);` | 87.36 | 94.06 | 91.66 | 0.953 | 1.026 |
| match_locale | `$sum += preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '', $matches);` | 195.25 | 140.01 | 132.99 | 1.468 | 1.053 |
| extract_locale | `if (preg_match('~^([a-z]{2})[_-]~', $r['locale'] ?? '', $matches)) { $sum += strlen($matches[1]); }` | 241.19 | 141.98 | 144.42 | 1.670 | 0.983 |
| if_tag | `if (preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '')) { ++$sum; }` | 91.35 | 92.37 | 75.69 | 1.207 | 1.220 |
| miss_tag | `if (!preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '')) { ++$sum; }` | 90.42 | 94.29 | 76.91 | 1.176 | 1.226 |
| strict_tag | `$sum += (int) (preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '') === 1);` | 97.64 | 101.61 | 97.80 | 0.998 | 1.039 |
| match_tag | `$sum += preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '', $matches);` | 180.54 | 116.75 | 116.75 | 1.546 | 1.000 |
| extract_tag | `if (preg_match('~#([a-zA-Z0-9_]+)~', $r['note'] ?? '', $matches)) { $sum += strlen($matches[1]); }` | 208.16 | 121.19 | 122.32 | 1.702 | 0.991 |
| if_word | `if (preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '')) { ++$sum; }` | 122.37 | 113.98 | 102.71 | 1.191 | 1.110 |
| miss_word | `if (!preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '')) { ++$sum; }` | 120.15 | 116.84 | 99.87 | 1.203 | 1.170 |
| strict_word | `$sum += (int) (preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '') === 1);` | 125.26 | 121.98 | 119.36 | 1.049 | 1.022 |
| match_word | `$sum += preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '', $matches);` | 233.81 | 150.05 | 154.77 | 1.511 | 0.969 |
| extract_word | `if (preg_match('~^(\p{L}+)~u', $r['meta']['label'] ?? '', $matches)) { $sum += strlen($matches[1]); }` | 279.81 | 161.37 | 164.26 | 1.703 | 0.982 |
