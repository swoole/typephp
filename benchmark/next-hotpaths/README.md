# Next optimization candidates

Generated JSON data is kept locally or as CI artifacts and is not tracked in
Git. Historical summaries below describe the recorded runs; their original
reports can be retrieved from Git history.

This directory records the audit and subsequent optimizations following compiler
commit `9d2e0ed0`. The initial measurements below identify the candidates; the
implemented results are reported separately at the end.

Build with the selected Release PHP/PHPX SDK, using separate output/build paths:

```sh
php ../../bin/tpc.php project.yml --job 1 -O2 --no-progress
./next_hotpaths_audit literal_construct 1000000
/opt/php-8.5-nts/bin/php -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 run.php literal_construct 1000000
```

Run each case sequentially, alternating TypePHP/Zend order across ten rounds.
Pin both to the same logical CPU if possible, discard round zero, validate
all checksums, and compare the remaining nine medians. Internal `cpu_ns` is
process user+system CPU time from `getrusage()`; `ns` is wall time from
`hrtime()`. Neither includes startup. Each process first warms up 1,000 calls.

The measured environment matches the previous hotpaths benchmark: PHP 8.5.1
Release/NTS, PHPX `788531f` built with `-O3`, GCC 11.4, generated code `-O2`
without LTO; Intel i7-8700K, logical CPU 2, Linux x86-64. The independent
container has a 4 GiB limit, no additional swap, and one CPU. All compilation
is serial. Zend has OPcache enabled and JIT disabled. Source hashes and
individual samples are recorded in `results-x86_64.json` (local report).

| Case | TypePHP CPU ms | Zend CPU ms | TypePHP time vs Zend | Checksum at 1M iterations |
| --- | ---: | ---: | ---: | ---: |
| `literal_construct` | 251.041 | 18.754 | +1238.60% | 6500000 |
| `literal_cached` (source control) | 19.595 | 29.824 | -34.30% | 6500000 |
| `clamp_computed` | 75.193 | 30.154 | +149.36% | 130977945 |
| `clamp_control` (source control) | 0.708 | 22.691 | -96.88% | 130977945 |
| `nested_read` | 21.130 | 25.098 | -15.81% | 6500000 |
| `property_arithmetic` | 47.524 | 31.654 | +50.14% | 73500000 |
| `property_cast` (source control) | 18.047 | 36.073 | -49.97% | 73500000 |

The percentage is `(TypePHP / Zend - 1) * 100%` for median CPU time, so a
positive number means TypePHP uses more CPU time. All 140 samples matched
their expected checksums. The three slower candidate cases lost all nine
paired comparisons; nested reads won all nine. Host load, CPU frequency and
cache contention can still affect these observations.

Source controls isolate work that can potentially be removed. They are not
candidate compiler builds and do not predict implementation speedups. The
integer clamp control permits vectorization. Cached literals are equivalent
for this read-only workload; a general compiler transformation must preserve
fresh-value semantics and copy-on-write on mutation. The explicit property
casts are equivalent only for the bounded integer values exercised here.

The initial proposed order was computed integer `min/max`, pure literal array reuse,
then typed property arithmetic. Their source frequency, generated C++ costs,
existing optimizations and correctness boundaries are documented in the
[performance audit](../../docs/zh-cn/PERFORMANCE_OPTIMIZATION_AUDIT.md).

## Implemented results

The candidate implements three changes:

- Computed integer `min/max` recursively proves native integer operands,
  snapshots calculations once, and emits comparisons. Global builtins and
  imported global aliases qualify; runtime namespace fallback, floats and
  overflow-capable varint mode keep their existing paths.
- Pure literal arrays reuse request-owned templates and return COW values.
  Read-only local destinations start with an immutable empty array to avoid
  allocating a HashTable before assignment. Runtime expressions, references,
  unpacking, and Big/Decimal values remain uncached.
- Integer arithmetic operands use native value snapshots. The implementation
  of `typephp_read_integer_property()` resides in PHPX's
  `src/typephp/typephp_property.cc`, declared in `include/typephp_helper.h`.
  Exact initialized ordinary receivers use their integer slot; subclasses,
  hooks, lazy objects and other slot states use Zend's checked read. Existing
  hoisted, readonly, explicit-cast and non-arithmetic paths stay unchanged.

The same benchmark source, Release/NTS PHP 8.5.1, Release PHPX and `-O2` flags
are used for all three engines. The baseline binary was preserved before
changes; both binaries load the same rebuilt PHPX library, containing the new
helper. No host SDK installation was modified. There are nine measured rounds
after round zero, with before/after/Zend order rotated. All 210 checksums match.

To reproduce the three-engine run after building both binaries:

```sh
TYPEPHP_BENCH_CPU=2 bash measure.sh /path/to/before /path/to/after /opt/php-8.5-nts/bin/php > samples.tsv
```

`TYPEPHP_BENCH_ITERATIONS` overrides one million iterations. CPU milliseconds
per million iterations below; positive differences against Zend mean TypePHP
takes more time.

| Case | Before | After | Zend PHP | CPU time reduction | After vs Zend time |
| --- | ---: | ---: | ---: | ---: | ---: |
| Computed integer min/max | 81.429 | 5.481 | 30.965 | 93.27% | -82.30% |
| Literal array construction | 261.169 | 40.571 | 19.668 | 84.47% | +106.28% |
| Integer property arithmetic | 50.142 | 19.642 | 31.997 | 60.83% | -38.61% |

All three targeted cases improved in every paired round. The literal case still
takes roughly 2.06 times Zend's CPU time: array value ownership, COW and the
remaining PHPX conversions/reads still cost work. These are microbenchmarks,
not application-wide speedup claims or guarantees on a shared machine.

Control workloads are also retained, including regressions/noise:

| Control | Before | After | Zend PHP | CPU time reduction | After vs Zend time |
| --- | ---: | ---: | ---: | ---: | ---: |
| `literal_cached` | 19.648 | 18.871 | 30.081 | +3.95% | -37.27% |
| `clamp_control` | 0.727 | 0.732 | 24.292 | -0.69% | -96.99% |
| `nested_read` | 22.021 | 23.421 | 25.218 | -6.36% | -7.13% |
| `property_cast` | 18.502 | 18.182 | 36.736 | +1.73% | -50.51% |

Nested reads were not optimized; their CPU time increased 6.36% in this run
and remains 7.13% below Zend. The inner generated read path is unchanged;
this audit does not attribute the control's difference to a specific cause.
An earlier broad property implementation increased explicit-cast time 23.50%;
that implementation was discarded. The final version limits the new path to
arithmetic and proven integer min/max operands.

Complete samples, source fingerprints and runtime hashes are in
`optimized-results-x86_64.json` (local report). The original
`results-x86_64.json` (local report) remains the initial audit snapshot.

Validation: 226 frontend tests / 923 assertions passed on PHP 8.4.14 and
8.5.1 Release/NTS; PHP 8.5 emits three existing `setAccessible()` test
deprecations. All 43 targeted native PHPTs passed. An extension was tested
across 50 sequential HTTP requests, then rebuilt after changing a cached
literal while preserving its mtime, and passed 50 more requests. The unchanged
source was reused during incremental conversion and the literal cache capacity
grew without invalidating its previous ID. These checks cover request cleanup,
COW, nested writes/references, defaults, hooks, snapshots and widening mode.
Container peak memory was 689,311,744 bytes under the 4 GiB hard limit; OOM
and OOM-kill counters remained zero.

## Further literal array optimization

The integer min/max and property arithmetic changes were committed separately:
Compiler `c628a577`, PHPX `863a57f`. The array changes were uncommitted when
this experiment was recorded.
The following experiment compares the preceding request-cache implementation
against constant propagation on top of that implementation. It is a new run;
its baseline timings must not be combined with the earlier run's percentages.

OPcache removes more work than array construction. The exact PHP 8.5.1 SDK's
before/after opcode dump for `freshLiterals()` shows:

```text
Before: ASSIGN $values array(...)
        FETCH_DIM_R $values "north"
        FETCH_DIM_R temporary ($index & 3)
After:  FETCH_DIM_R array(...) ($index & 3)
```

The optimized function has five opcodes and one CV instead of ten opcodes and
two CVs. The fixed prefix is resolved during optimization and the local array
binding disappears. The static-array source control retains `BIND_STATIC`
and both dimension reads, explaining why source-level static caching alone
does not reproduce OPcache's best path.

Storage also differs: Zend's `debug_zval_dump()` reports the root and child as
`interned`, including when `opcache.optimization_level=0`. TypePHP's request
templates are ordinary refcounted arrays. With OPcache on and JIT off in both
configurations, disabling all optimizer passes raises the fresh-literal CPU
median from 18.768 to 31.583 ms. Enabling optimization therefore reduces time
40.58% in that separate control run. This measures the combined optimizer
effect; it does not isolate a single pass or the cost of array reference counts.

TypePHP now eliminates an unchanged local literal binding and folds its
constant-key prefixes. In this example only the child `[3, 5, 7, 11]` is loaded
from the request cache, followed by one native `Array::get(index & 3)` read.
The root CV, string-key lookup and intermediate Array/Variant conversions are
removed. The cold template factory and COW semantics remain.

Eligibility is conservative: a single pure literal assignment, no mutation or
escaping alias, and literal first-dimension keys. Dynamic root keys, argument
passing, references, closure captures, `compact()` and its imported aliases,
static declarations, `isset`, `empty` and `??` retain the runtime binding.
Generators, by-reference returns, globals/statics, typed array contracts and
WASI targets do not use binding elimination. Nested constructor errors are
checked before discarding overwritten entries or unused branches.

Same SDK, PHPX library, source, flags, CPU affinity and serial 4 GiB container
as above. Ten rounds rotate before/after/Zend order; discard round zero and
take nine CPU medians. Every one of the 210 checksums matches.

| Case | Previous cache ms | Constant propagation ms | Zend ms | CPU time reduction | After vs Zend time |
| --- | ---: | ---: | ---: | ---: | ---: |
| `literal_construct` | 39.632 | 12.392 | 18.264 | 68.73% | -32.15% |
| `literal_cached` | 18.175 | 17.906 | 29.422 | 1.48% | -39.14% |
| `clamp_computed` | 5.459 | 5.384 | 30.006 | 1.37% | -82.06% |
| `clamp_control` | 0.714 | 0.724 | 22.400 | -1.40% | -96.77% |
| `nested_read` | 23.302 | 23.685 | 24.171 | -1.64% | -2.01% |
| `property_arithmetic` | 19.076 | 19.797 | 30.185 | -3.78% | -34.41% |
| `property_cast` | 18.892 | 18.448 | 35.760 | 2.35% | -48.41% |

Only `literal_construct` is the new optimization target; all nine paired
rounds improved. Other cases are controls, including their small increases.
The ratio against Zend is `(after / Zend - 1) * 100%`, measuring CPU time,
not throughput. These warm-call results exclude startup and cold requests;
they do not establish an application-wide advantage. TypePHP still uses
request-owned templates rather than OPcache's persistent constant storage.

Validation: PHP 8.4.14 and 8.5.1 each pass 253 frontend tests / 958 assertions;
PHP 8.5 reports the same three existing test deprecations. All 45 targeted
native PHPTs pass; the final two extended cases were rerun and their outputs
also match Zend. The extension passes 50 sequential HTTP requests before and
50 after a literal change preserving mtime, exercising the new folded prefix
as well as request cleanup, COW and incremental IDs. The final benchmark
rebuild produces exactly the measured binary hash. Peak container memory is
689,152,000 bytes, with no OOM events.

Raw samples, source/binary hashes and optimizer controls:
`array-constant-results-x86_64.json` (local report).
Exact SDK opcode excerpts, generated C++ and array storage observations:
[array-constant-opcodes.txt](array-constant-opcodes.txt).
