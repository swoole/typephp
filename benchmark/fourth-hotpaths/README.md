# Fourth hotpath audit

Generated JSON data is kept locally or as CI artifacts and is not tracked in
Git. Historical summaries below describe the recorded runs; their original
reports can be retrieved from Git history.

The preceding production optimizations are committed as Compiler `4fa2673f`
and PHPX `3212366`. This round adds audit workloads and generated-C++ prototypes
to select the next work. Production Compiler and PHPX sources stayed at those
commits during the audit. The subsequent implementation is recorded below.
Previously frozen membership, foreach, nested reads and native
result-storage work remains outside this round.

Recommended order: existing array-bucket integer writes, single-level array
`??`, then single-level array `isset`. The prototypes show removable work in
these paths. Ordinary append and dynamic associative construction are deferred.

## Frequency and eligibility

The same manifest contains 534 application files (shop 4, PAL 76, RA2 454)
and 223 compiler files. All 757 parse. Vendor, generated code and tests are
excluded by that manifest. Counts are lexical occurrences, including their
lexical loop nesting; they are not runtime profiles or type proofs.

| Syntax | Application sites | In loops | Compiler sites |
| --- | ---: | ---: | ---: |
| Array keyed assignments | 2231 | 1007 | 653 |
| Keyed assignments with a variable root | 1086 | 546 | 372 |
| String-literal key assignments | 1199 | 328 | 90 |
| Array `??` dimensions | 1233 | 588 | 640 |
| `??` with variable root and literal int/string key | 838 | 405 | 402 |
| Array dimensions queried by `isset` | 873 | 330 | 522 |
| `isset` with variable root and literal int/string key | 220 | 85 | 64 |
| Runtime arrays with distinct nonnumeric string-literal keys | 841 | 356 | 243 |
| Array append assignments | 861 | 589 | 976 |

The `isset` row counts queried dimensions: a multi-operand `isset` can query
more than one. There are 852 application `isset` constructs in total. `??=` is
counted separately (one application array-dimension occurrence); it is not
included in the 1,233 `??` row.

Write counts do not prove that a key exists or the RHS uses native Int storage.
Only 497 application dimension assignments, including append, have a direct
scalar/constant RHS; variables and expressions need compiler storage analysis.
Presence helpers require an actual Array receiver and proven Int/String key
storage. Dynamic ArrayAccess objects and property/mixed receivers need their
existing paths unless their actual storage is proved and evaluation captured.
The literal-key subsets are useful bounds, not the complete eligible subset.

The scan also found relatively few application `substr` (83), `str_contains`
(48), `str_starts_with` (25), `str_ends_with` (13), `sprintf` (12) and `trim`
(7) calls. These rank below the frequent array paths. Native scalar arithmetic,
known-array count, already optimized min/max and intdiv remain deferred.

Per-file fingerprints, examples and complete counts: `usage-x86_64.json` (local report).
To scan a fresh checkout from the repository root:

```sh
php benchmark/create-source-manifest.php /tmp/typephp-sources.json compiler=src
php benchmark/fourth-hotpaths/scan.php /tmp/typephp-sources.json /tmp/fourth-usage.json
```

## Generated code and prototypes

### Existing array-bucket scalar writes

The baseline emits `values.item(key, true) = i`. This separates as needed,
locates the bucket, constructs a writable Variant view, assigns the integer
and destroys the wrapper. A typed Array/Int store can retain COW and reference
handling while updating an ordinary bucket without that writable wrapper.
The prototype directly stores into an existing nonreference slot and releases
its old value after installing the replacement. Reference and missing slots
use the existing `item()` assignment path.

The workload overwrites an existing string/integer bucket sixteen times per
call. It does not measure new-key insertion. Before production use, check
missing-key performance, references into typed properties, COW, old-value
destructors that reenter PHP, exceptions and aliasing. Generic assignment's
`php::copyValue()` key/RHS captures must stay at their existing evaluation
points. A native integer fast path cannot be selected merely because PHP's
declared type looks numeric; widened integer and mixed storage need guards at
compile time or their existing fallback.

### Single-level array coalesce

The baseline already has a direct single-level lookup inside `exists_impl()`.
It still creates an operation/key Variant and materializes both a fetched
value and a second selection result:

```cpp
if (php::exists(values, {{php::ArrayDimFetch, php::Var(key)}}, fetched)) {
    selected = fetched;
} else {
    selected = 7L;
}
```

The prototype uses a typed lookup helper and one owned snapshot:

```cpp
if (!typephp_fourth_audit::present(values, key, selected)) {
    selected = 7L;
}
```

The hit's value is still copied into a Variant. The optimization removes a
wrapper and a redundant assignment, not a required value snapshot. Production
lowering must keep the fallback lazy, receiver/key evaluation once, temporary
cleanup correct, and reference/null/undefined semantics unchanged. This audit
covers literal keys, integer payloads, hit/null/missing/zero and a literal
fallback, not arbitrary fallback effects. Generic chains and nested reads are
outside this candidate's scope.

### Single-level array isset

The baseline similarly calls `php::exists` with an operation/key Variant. The
prototype directly finds an Int/String key in a proven Array, dereferences
the found value and rejects null/undefined, without fetching an owned value.
This removes operation/key packaging and general argument dispatch. The
operation chain is an initializer list: there is no vector allocation to
remove, and the existing single-level fast lookup is not new work.
Multi-operand short circuit, numeric-string keys, negative integer keys and
ArrayAccess/property magic require their established behavior in production.

Helpers belong in PHPX when implemented for production. These
[prototype helpers](prototypes.h) are benchmark-only C++, marked GCC
`noinline,noipa`. They model a runtime call boundary without cross-procedure
specialization, but are still compiled in the benchmark TU rather than a
shipped PHPX library. The production implementation must be measured again.

Baseline excerpts: [generated-paths.txt](generated-paths.txt).
Prototype excerpts: [prototype-generated-paths.txt](prototype-generated-paths.txt).

## Measurements

PHP 8.5.1 Release/NTS, debug off; Zend OPcache enabled, JIT disabled. PHPX
Release `-O3`, generated C++ `-O2`, GCC 11.4, no LTO. Shared i7-8700K host,
logical CPU 2, independent container capped at 4 GiB, no extra swap, one CPU.
All native compilation and linking is serial. The same PHPX library is used
by both AOT executables because this experiment changes benchmark C++ only.

Each process warms 1,000 calls. Ten rounds rotate current/prototype/Zend order;
round zero is discarded, leaving nine process CPU-time medians per million
iterations. Startup is excluded; wall time is also retained. Append/overwrite
workloads perform sixteen updates per call. All 330 final outputs pass their
checksums. Both percentages below describe CPU time, not throughput.

| Case | Current ms | Prototype ms | Zend ms | Prototype reduction | Current vs Zend | Prototype vs Zend | Paired wins / 9 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `coalesce_string` | 61.866 | 45.724 | 26.297 | 26.09% | +135.26% | +73.88% | 7 |
| `coalesce_integer` | 55.224 | 44.649 | 25.811 | 19.15% | +113.96% | +72.98% | 8 |
| `isset_string` | 48.479 | 34.056 | 27.235 | 29.75% | +78.00% | +25.04% | 8 |
| `key_exists_string` | 38.205 | 36.973 | 31.527 | 3.22% | +21.18% | +17.27% | 7 |
| `associative_three` | 91.273 | 99.421 | 68.144 | -8.93% | +33.94% | +45.90% | 4 |
| `associative_eight` | 175.593 | 176.193 | 122.459 | -0.34% | +43.39% | +43.88% | 5 |
| `append_sixteen` | 188.764 | 160.698 | 204.159 | 14.87% | -7.54% | -21.29% | 8 |
| `fill_sixteen_control` | 107.907 | 106.047 | 76.392 | 1.72% | +41.25% | +38.82% | 5 |
| `overwrite_string` | 318.885 | 207.656 | 231.795 | 34.88% | +37.57% | -10.41% | 9 |
| `overwrite_integer` | 251.638 | 186.979 | 202.324 | 25.70% | +24.37% | -7.58% | 8 |
| `scalar_control` | 0.741 | 0.733 | 16.238 | 1.08% | -95.44% | -95.49% | 6 |

Reduction is `(1 - prototype / current) * 100%`. Zend difference is
`(engine / Zend - 1) * 100%`; positive means more time. After the prototype,
coalesce still takes 73.88%/72.98% more time than Zend, and isset 25.04% more.
Existing-bucket writes take 10.41%/7.58% less time than Zend in these workloads.
These are warm microbenchmarks, not application-wide improvements.

The scalar, array-fill and key-exists controls remain unchanged. Their final
CPU medians move by 1.08%, 1.72% and 3.22% respectively. Shared-host and code
layout variation also affect the targets; gains are not assigned to individual
machine instructions. Full raw output and all earlier batches are retained.

## Deferred candidates and validation limits

- Distinct nonnumeric literal keys occur frequently, but replacing
  `zend_symtable_update()` with `zend_hash_add_new()` did not show stable gains:
  the final three-key case takes 8.93% more time, and eight-key takes 0.34% more.
  Earlier 200k-iteration batches also disagree. Hash construction still needs
  bucket initialization, key ownership and payload copies. Do not ship this
  substitution. Key-shape reuse would be a separate, more complex experiment.
- Integer append removes wrappers in the prototype and saves 14.87%, but the
  current workload already takes 7.54% less time than Zend. It ranks below
  existing keyed writes and the larger remaining presence/coalesce gaps.
- `array_key_exists` already generates `values.offsetExists(key)`; its unchanged
  control moves only 3.22% in the final run. It needs no new general chain path.
- `array_fill` directly calls PHPX, which preallocates storage and uses Zend's
  packed-fill macros for a zero start index. The full workload is 41.25% slower
  than Zend. There are 76 application sites, only 17 in loops. The measurement
  includes parameter/return/array ownership and consuming reads; it does not
  isolate fill itself. Defer this behind the more frequent syntax with
  demonstrated removable work.

This round validates benchmark checksums, not a production semantic regression
suite. No new Compiler/PHPX runtime optimization is installed. The prior
commits retain their reported regression/self-bootstrap validation. Before
shipping the next candidates, add semantic regressions and real application
measurements, including new-key insertion and reference/destructor cases.

Four data sets are kept separately: initial screen 220 samples at 200k
iterations; direct-presence-only prototype 330 at 200k; fused coalesce prototype
330 at 200k; final fused prototype with `noinline,noipa` 330 at one million.
All 1,210 checksums pass. Do not combine batches to calculate percentages.
This round's container peak is 363,671,552 bytes, with zero OOM events.

## Reproduction

Run native commands only in the authorized memory-capped serial build
environment, using the same Release/NTS SDK and PHPX. Preserve full build logs.

```sh
php ../../bin/tpc.php project.yml --job 1 -O2 --no-progress > /tmp/fourth-build.log 2>&1
python3 build-prototype.py /tmp/fourth-build.log /tmp/fourth-prototype
TYPEPHP_BENCH_CPU=2 bash measure.sh ./fourth_hotpaths_audit /opt/php-8.5-nts/bin/php /tmp/fourth-prototype/prototype > /tmp/fourth-samples.tsv
```

`build-prototype.py --prepare-only` writes C++/commands without compiling;
then execute `bash -e commands.txt` inside the capped environment. The script
asserts the expected generated expressions before replacing them. Set
`TYPEPHP_BENCH_ITERATIONS=200000` to reproduce an earlier batch's iteration count.

Full metadata, hashes and medians: `results-x86_64.json` (local report).
Raw runs: [screen-samples.tsv](screen-samples.tsv),
[presence-only-samples.tsv](presence-only-samples.tsv),
[fused-200k-samples.tsv](fused-200k-samples.tsv),
[prototype-samples.tsv](prototype-samples.tsv).

## Production implementation and measurements (2026-12-01)

The audit was committed as Compiler `ac9649b1`. The three optimizations are now
implemented in the Compiler/PHPX working trees. These measurements use the
actual PHPX library implementation, without benchmark C++ substitutions.

- PHPX `Array::assignInteger()` lives in `src/core/array.cc`. It performs COW,
  finds or creates an integer/string key, and uses Zend's assignment primitive
  to update the slot. Typed reference checks follow the executing function's
  strict policy. The replacement is installed before old-value destruction,
  so destructors can reenter PHP without invalidating an unfinished write.
- PHPX `Array::issetValue()` has native Int/String key overloads, with optional
  owned result capture. It rejects null/undefined. Presence is computed before
  releasing an old result that could mutate the source during destruction;
  value capture copies the source before releasing the destination's old value.
  The name avoids the system headers' `isset` macro.
- The Compiler selects these methods from actual C++ storage for side-effect-free
  variable/literal operands. Integer writes currently cover unused assignment
  results with native Int RHS. Mixed, computed, reference-wrapper, global/static,
  typed-array contract and widened-integer paths retain their established lowering
  when native storage cannot be proved. Existing key/RHS value captures and
  evaluation points remain intact.
- A Variant-valued direct-array `??` uses its result as the fetched snapshot,
  removing the second selection assignment. Its fallback and captured pre/post
  statements remain inside the missing/null branch. Other selection types and
  complex chains retain their existing lowering.

The main benchmark source is unchanged from the audit. Baseline executable is
Compiler `4fa2673f` with PHPX `3212366`; the candidate is `ac9649b1` plus the
uncommitted implementation. The before executable loads its saved old PHPX
library; the after executable loads the new library. Loader paths, executable
and library hashes and source fingerprints are recorded in
`optimized-results-x86_64.json` (local report).

New-key insertion was also measured in [write-edge.php](write-edge.php): sixteen
integer-key inserts or three string-key inserts per call. Its baseline is built
with the prior versions of the four changed Compiler files and uses the old
runtime. The generated baseline has no `assignInteger()` calls; the candidate
has four. Both compile with the same flags and declarations. The extra header
declarations do not change existing Array layout or inline implementations.

PHP 8.5.1 Release/NTS, PHPX Release `-O3`, GCC 11.4, generated code `-O2`, no
LTO; same CPU 2 affinity and independent 4 GiB/one-CPU container, no extra swap.
Zend uses OPcache with JIT disabled. Every process warms 1,000 calls. Ten
rounds rotate before/after/Zend order; discard round zero and take nine CPU-time
medians per million calls. All 330 main and 60 insertion outputs pass checksums.
This is a new batch; earlier prototype numbers are not used in these ratios.

| Case | Before ms | After ms | Zend ms | CPU time reduction | After vs Zend | Paired wins / 9 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `coalesce_string` | 62.550 | 50.840 | 29.028 | 18.72% | +75.14% | 8 |
| `coalesce_integer` | 60.108 | 48.599 | 29.174 | 19.15% | +66.58% | 8 |
| `isset_string` | 50.714 | 36.016 | 27.821 | 28.98% | +29.46% | 8 |
| `key_exists_string` | 40.865 | 41.243 | 33.433 | -0.92% | +23.36% | 4 |
| `associative_three` | 98.464 | 98.341 | 69.302 | 0.12% | +41.90% | 6 |
| `associative_eight` | 181.511 | 177.969 | 118.595 | 1.95% | +50.06% | 8 |
| `append_sixteen` | 212.301 | 192.549 | 219.199 | 9.30% | -12.16% | 6 |
| `fill_sixteen_control` | 112.483 | 105.719 | 72.863 | 6.01% | +45.09% | 4 |
| `overwrite_string` | 288.210 | 229.627 | 258.963 | 20.33% | -11.33% | 9 |
| `overwrite_integer` | 248.189 | 146.345 | 212.453 | 41.03% | -31.12% | 9 |
| `scalar_control` | 0.733 | 0.741 | 17.774 | -1.09% | -95.83% | 3 |
| `insert_integer` | 339.354 | 236.693 | 306.314 | 30.25% | -22.73% | 8 |
| `insert_string` | 115.977 | 88.905 | 96.284 | 23.34% | -7.66% | 9 |

Reduction is `(1 - after / before) * 100%`; Zend difference is
`(after / Zend - 1) * 100%`. Positive means more CPU time. Existing string/integer
bucket writes now take 11.33%/31.12% less time than Zend. New string/integer key
inserts take 7.66%/22.73% less time. Coalesce still takes 75.14%/66.58% more time,
and isset takes 29.46% more. No claim of whole-application or cold-request gains
is made.

All controls are retained. The unchanged key-exists and scalar controls take
0.92% and 1.09% more time; array-fill takes 6.01% less, and ordinary append takes
9.30% less despite no append optimization in this change. Shared-host and code
layout effects remain visible. These control changes are not attributed to
the new helpers, and this report does not claim every path improves.

Validation of the production implementation:

- All 103 array/coalesce/isset-empty/reference/ArrayAccess/typed-array PHPTs pass,
  with no skips or warnings. The three new fixtures also match independent
  Release/NTS Zend output (removing only the TypePHP integer-widening directive
  for the Zend oracle).
- Eleven PHPX native tests pass, including six new tests for COW, numeric and
  binary string keys, insertion/next-free index, references into typed properties,
  destructor reentry and exceptions, and snapshots when old-result destruction
  replaces the source. The standalone runner uses a real Zend function frame,
  as the SDK test harness does. The initial bare-embed failure log is preserved.
- The PHP 8.5 full core run covered 3,701 tests; the only failure was an obsolete
  `item()` codegen assertion. It was updated to `assignInteger()` and the affected
  eight tests / 52 assertions passed. Other core tests passed; no production
  source changed after that full run. The environment still reports the baseline's
  69 warnings, 40 deprecations and 8 skips. The failed full-run log is retained;
  this is a full run plus a targeted assertion recheck, not a second full run.
- PHP 8.4 affected frontend/codegen coverage passes 136 tests / 330 assertions;
  the new `array.cc` also passes C++ syntax checking with PHP 8.4's actual headers.
- Compiler self-build compiles and links 195 translation units, then passes
  compiled interface, trait self, request autoload, diagnostic exception and
  compiled completion callback signature checks.

All native work was serial. Container peak was 2,195,333,120 bytes with zero
OOM/OOM-kill events. Intermediate failed attempts are not counted as passes.
The production changes remain uncommitted in both repositories.

Reproduce using separately built executable/library pairs in the same protected
environment:

```sh
TYPEPHP_BENCH_CPU=2 bash measure-production.sh /path/to/before /path/to/before-phpx/lib /path/to/after /path/to/after-phpx/lib /opt/php-8.5-nts/bin/php > /tmp/optimized-samples.tsv
TYPEPHP_BENCH_CPU=2 bash measure-production.sh /path/to/edge-before /path/to/before-phpx/lib /path/to/edge-after /path/to/after-phpx/lib /opt/php-8.5-nts/bin/php write-edge > /tmp/optimized-write-samples.tsv
```

The insertion executable uses [write-edge.yml](write-edge.yml). Candidate C++:
[optimized-generated-paths.txt](optimized-generated-paths.txt). Raw data:
[optimized-samples.tsv](optimized-samples.tsv),
[optimized-write-samples.tsv](optimized-write-samples.tsv).

## Further presence optimization (2026-12-01)

The preceding production changes are now committed locally as Compiler
`a9f6b0da` and PHPX `b807a7e`. These commits are the baseline for this section.
The following additional changes are in the working trees.

The two coalesce workloads explicitly consume an integer:
`(int)($values[$key] ?? 7)`. The compiler can fuse selection and conversion
when the receiver has actual Array storage, the key has actual Int/String
storage, and the default is a pure native integer variable or literal.
Generated C++ calls `Array::getInteger()` / `getIntegerStringKey()` without
creating a Variant for an integer payload. PHPX handles missing/null values,
reference dereferencing and non-integer Zend conversions in `array.cc`.
Conversions own a snapshot across callbacks; throwing error handlers and
source mutation retain exception/destructor behavior. Impure or mixed defaults,
widened integers and typed-array contracts retain the general lowering.

For proven nonnumeric literal keys, `issetStringKey()` uses `zend_hash_find()`
and the null/reference test directly. Its boolean path is a small inline
method; result capture and integer conversion remain in `array.cc`.
Integer-looking strings conservatively retain Zend key normalization, including
out-of-range spellings whose treatment depends on the target integer width.
Dynamic string keys also retain normalization. Existing exported boolean
`issetValue()` symbols remain available to previously built binaries.

An owned Variant array temporary can now initialize an Array by transferring
its value, removing an extra reference-count operation on the argument path.
Reference/indirect inputs still capture a dereferenced value, and non-array/null
inputs keep the previous conversion and validation behavior. Array COW and
shared element references remain intact. Generic mixed coalesce captures its
output before destroying the previous result; reference/indirect output views
retain the checked assignment path.

A callback regression also exposed a pre-existing computed assignment-key
ordering error in the simple Array write path. The old-version isolated probe
reproduces it. Computed keys now use the existing sequenced assignment path:
key value capture precedes RHS evaluation, and both operands retain
`php::copyValue()` snapshots. Literal and plain-variable key fast paths are
unchanged. Both benchmark generated sources were checked after regeneration
against their measured SHA-256 values; both regenerated executables are also
byte-for-byte identical to their measured versions.

The environment and sampling method match the preceding section. Each engine
runs one million iterations, rotating engine order over ten rounds and dropping
round zero. Values below are medians of nine process CPU times, not wall time
or throughput. Old executables use the saved old PHPX library; candidates use
the new library. Zend is PHP 8.5.1 Release/NTS with OPcache enabled and JIT off.
Positive `After / Zend − 1` means TypePHP takes more CPU time. The primary
coalesce keys are literal `score` and `0`; the dynamic string-key edge workload
returns mixed, so it does not measure dynamic string-key integer fusion.

| Case | Before ms | After ms | Zend ms | Time reduction | After / Zend − 1 | Paired wins / 9 |
|---|---:|---:|---:|---:|---:|---:|
| `coalesce_string` | 43.354 | 27.606 | 25.751 | 36.32% | +7.20% | 9 |
| `coalesce_integer` | 41.529 | 26.408 | 24.000 | 36.41% | +10.03% | 8 |
| `isset_string` | 39.716 | 31.316 | 25.982 | 21.15% | +20.53% | 7 |
| `key_exists_string` | 37.760 | 38.485 | 31.327 | -1.92% | +22.85% | 5 |
| `associative_three` | 91.542 | 86.482 | 63.501 | 5.53% | +36.19% | 7 |
| `associative_eight` | 160.592 | 163.235 | 105.889 | -1.65% | +54.16% | 3 |
| `append_sixteen` | 165.553 | 154.854 | 187.911 | 6.46% | -17.59% | 7 |
| `fill_sixteen_control` | 102.462 | 92.900 | 65.785 | 9.33% | +41.22% | 5 |
| `overwrite_string` | 203.661 | 181.986 | 218.691 | 10.64% | -16.78% | 9 |
| `overwrite_integer` | 129.397 | 135.835 | 183.818 | -4.98% | -26.10% | 2 |
| `scalar_control` | 0.727 | 0.724 | 15.572 | 0.41% | -95.35% | 4 |
| `mixed_string` | 56.807 | 53.227 | 29.412 | 6.30% | +80.97% | 7 |
| `mixed_integer` | 50.679 | 45.945 | 28.526 | 9.34% | +61.06% | 8 |
| `variable_isset` | 37.550 | 36.420 | 30.690 | 3.01% | +18.67% | 6 |
| `numeric_string_isset` | 39.845 | 36.841 | 28.406 | 7.54% | +29.69% | 6 |

The three targeted workloads reduce CPU time by **36.32%, 36.41%, 21.15%**,
respectively. They still take **7.20%, 10.03%, 20.53%** more time than Zend.
These coalesce gains describe integer consumers, not every mixed-result `??`.
The separate mixed-result workloads improve by only 6.30% and 9.34% and still
cost 80.97% and 61.06% more than Zend. Variable-key and numeric-string-key
`isset` retain normalization and show smaller changes. The shared host also
moves controls: array-fill takes 9.33% less time while integer overwrite takes
4.98% more. Those changes are retained rather than attributed to the new
presence helpers; no whole-application or cold-request gain is inferred.

Validation of the final sources:

- 17 PHPX native tests pass, covering direct stores/presence, owned result
  replacement and reentry, reference/indirect outputs, integer conversions,
  exact binary/string keys, Array argument ownership, COW and failure inputs.
- All 106 affected PHPTs pass, including three new fixtures for integer
  consumption, warning/throwing handlers and Array argument value transfer.
  Four selected PHPT outputs independently match Zend, including lazy defaults
  and computed assignment-key ordering.
- The complete PHP 8.5 core run passes 3,701 tests / 11,846 assertions without
  failures; it retains the baseline's 69 warnings, 40 deprecations and 8 skips.
- PHP 8.4 affected coverage passes 136 tests / 342 assertions. `array.cc` passes
  C++ syntax checking against PHP 8.4's actual headers.
- The compiler self-build covers 195 translation units and passes the bootstrap
  signature integration checks. Core, PHPT and self-build checks were repeated
  after the computed-key ordering fix.
- The old main binary loads the new PHPX library and returns the expected
  checksum in the ABI smoke check. All work remains serial in the independent
  4 GiB container, with a peak of 2,565,992,448 bytes (2.39 GiB) and zero
  OOM/OOM-kill events. Failed exploratory logs remain
  under `/tmp/typephp-hotpaths-20261130/presence-opt/` and are not counted as passes.

`presence-results-x86_64.json` (local report),
[generated paths](presence-generated-paths.txt),
[primary raw samples](presence-samples.tsv), and
[presence edge samples](presence-edge-samples.tsv) record this final batch.
The additional workloads use [presence-edge.yml](presence-edge.yml):

```sh
TYPEPHP_BENCH_CPU=2 bash measure-production.sh /path/to/before /path/to/before-phpx/lib /path/to/after /path/to/after-phpx/lib /opt/php-8.5-nts/bin/php > /tmp/presence-samples.tsv
TYPEPHP_BENCH_CPU=2 bash measure-production.sh /path/to/edge-before /path/to/before-phpx/lib /path/to/edge-after /path/to/after-phpx/lib /opt/php-8.5-nts/bin/php presence-edge > /tmp/presence-edge-samples.tsv
```

All 450 final checksums match. A first phase before the owned Array argument
transfer is retained separately as [phase-one main samples](presence-phase1-samples.tsv)
and [phase-one edge samples](presence-phase1-edge-samples.tsv), with another
450 matching checksums. Its medians are not divided against the final batch.
The edge baseline was built with the two baseline compiler traits before the
ownership-transfer constructor was introduced, so its inline constructor
behavior also matches the old version.
