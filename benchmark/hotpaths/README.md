# Literal membership, expression iteration and native result storage

Generated JSON data is kept locally or as CI artifacts and is not tracked in
Git. Historical summaries below describe the recorded runs; their original
reports can be retrieved from Git history.

These workloads cover three common compiler paths: strict membership in small
literal sets, iteration over array-valued expressions, and nested calls that
return native String/Array values. Build the same source with the baseline and
candidate compilers in separate build directories, using matching PHP/PHPX and
identical C++ flags.

From this directory:

```sh
php ../../bin/tpc.php project.yml --job 1 --no-progress -O2 -o hotpath_benchmark
./hotpath_benchmark string_current 1000000
php run.php string_current 1000000
```

| Case | Checksum for 1,000,000 iterations | Purpose |
| --- | ---: | --- |
| `int_current` | 250000 | Native integer needle, four literal values |
| `mixed_current` | 250000 | Variant needle, four literal values |
| `string_current` | 750000 | String needle, three literal values |
| `foreach_expression` | 120000000 | Array expression, value-only iteration |
| `foreach_key_value` | 240000000 | Array expression, key/value iteration |
| `string_chain` | 7000000 | `strlen(substr(...))` |
| `array_chain` | 13000000 | `strlen(implode(..., array_values(...)))` |

`int_direct`, `string_direct` and `foreach_local` are source-level controls;
they are not substitutes for comparing the same source across compiler builds.
The foreach cases visit sixteen elements per outer iteration.

The program warms up before measuring, reports internal elapsed nanoseconds
(`ns`) and process user+system CPU nanoseconds (`cpu_ns`, using `getrusage()`),
and prints a checksum. Both exclude process startup. Verify every checksum,
rotate execution order, discard round zero, then compare medians of nine runs.
Use Release runtimes for production conclusions. C++ can inline, vectorize or
simplify constant-set loops; their ratios are not application-wide speedups.

Build the source with each compiler in separate directories, then run:

```sh
TYPEPHP_BENCH_CPU=2 bash measure.sh /path/to/before /path/to/after /opt/php-8.5-nts/bin/php > samples.tsv
```

The optional CPU setting pins all three engines to the same logical CPU.
The script runs sequentially and emits round, engine and JSON columns. Zend
uses OPcache with JIT disabled; ensure the selected PHP provides OPcache.
`TYPEPHP_BENCH_ITERATIONS` overrides the default million iterations. On shared
machines CPU time excludes scheduler waits, but CPU frequency and cache
contention still affect results.

## Release/NTS measurements, 2026-11-30

Baseline: `3010f988`; candidate: this change. PHP 8.5.1 Release/NTS from
`/opt/php-8.5-nts`, PHPX `788531f` freshly built in Release mode (`-O3`),
GCC 11.4, generated code `-O2 -std=c++17`, no LTO. Both TypePHP builds link
the same PHP/PHPX libraries. Intel i7-8700K, Linux x86-64, logical CPU 2;
independent Docker container limited to one CPU, 4 GiB and zero additional swap.

Each cell is median process CPU milliseconds for 1,000,000 iterations, after
discarding round zero. All 210 samples passed checksum validation. Complete
samples, wall-clock timings and source hashes are in
`results-x86_64.json` (local report).

| Case | Before | After | CPU time reduction | Zend PHP | After vs Zend CPU time |
| --- | ---: | ---: | ---: | ---: | ---: |
| Integer literal membership | 162.328 | 0.935 | 99.4% | 33.229 | -97.19% |
| Mixed literal membership | 157.211 | 8.100 | 94.8% | 33.086 | -75.52% |
| String literal membership | 171.178 | 29.503 | 82.8% | 41.074 | -28.17% |
| Expression foreach, values | 302.662 | 276.870 | 8.5% | 225.914 | +22.56% |
| Expression foreach, keys/values | 642.498 | 427.744 | 33.4% | 311.493 | +37.32% |
| String result chain | 45.807 | 37.580 | 18.0% | 52.229 | -28.05% |
| Array result chain | 134.296 | 108.347 | 19.3% | 79.208 | +36.79% |

Always report the measured percentage difference against Zend PHP when a gap
remains. The last column is `(TypePHP after / Zend PHP - 1) * 100%`, using
median CPU time for equal work: positive means TypePHP takes more CPU time,
negative means less. This is a time difference, not a throughput percentage.

The integer loop benefits from C++ loop optimization and vectorization; its
ratio is specific to this workload. Values/key-value foreach improved in 7/9
and 8/9 paired CPU samples respectively; other cases improved in all nine.
Host load caused substantial variation, so percentages are observations rather
than timing guarantees. Earlier wall-clock-only measurements were less stable,
particularly for the array chain. These measurements do not establish an
application-wide gain. Foreach and the array chain still trail Zend PHP in
this workload; membership and the string chain are faster here.

Validation: 162 code-generation tests (521 assertions) passed on PHP 8.4.14,
8.5.7 and 8.5.1 Release/NTS; 20 targeted native PHPTs passed on Release/NTS.
The checks cover strict types, binary strings, single evaluation, references,
array snapshots, iteration targets, exceptions and namespace fallbacks.
