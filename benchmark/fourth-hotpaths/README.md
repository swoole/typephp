# Fourth hotpath audit

The preceding production optimizations are committed as Compiler `4fa2673f`
and PHPX `3212366`. This round adds audit workloads and generated-C++ prototypes
to select the next work. Production Compiler and PHPX sources stay at those
commits. Previously frozen membership, foreach, nested reads and native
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

Per-file fingerprints, examples and complete counts: [usage-x86_64.json](usage-x86_64.json).
Rescan with `php scan.php ../third-hotpaths/usage-x86_64.json /tmp/fourth-usage.json`.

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

Full metadata, hashes and medians: [results-x86_64.json](results-x86_64.json).
Raw runs: [screen-samples.tsv](screen-samples.tsv),
[presence-only-samples.tsv](presence-only-samples.tsv),
[fused-200k-samples.tsv](fused-200k-samples.tsv),
[prototype-samples.tsv](prototype-samples.tsv).
