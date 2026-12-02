# Empty-array representation and packed-fill audit

This audit adds **two runtime priorities** beyond the previous native-return and
property-count findings: explicit allocation-free array values for ordinary
local slots/empty literals, and a packed `array_fill()` loop that handles the
source value/reference count once. Production Compiler/PHPX are unchanged by
this audit; Compiler baseline is `888ff7ef`, with the existing Release SDK.
The previous foreach, array-chain, membership, general native-result-storage
inference and ordinary scalar array-read work remains deferred.

## Frequency and scope

All **760 files** parse: 536 application files and 224 compiler files. This round
also separates filenames ending in Check/Probe/Test. That removes 201 application
files, leaving a 335-file filename subset; it is not a call-graph/profile-based
production classification. Counts are lexical candidates, not executions or
proof of native ABI eligibility.

| Application pattern | All sites / in loops | Excluding Check/Probe/Test sites / in loops |
| --- | ---: | ---: |
| Simple-local array literal assignments | 951 / 247 | 580 / 116 |
| Empty literals under functions, including defaults | 2337 / 686 | 1471 / 331 |
| Empty-literal assignments, any target | 1178 / 348 | 698 / 107 |
| Explicit return [] | 94 / 18 | 93 / 18 |
| array_fill calls | 76 / 17 | 49 / 13 |
| array_fill with literal count at most 32 | 16 / 0 | 14 / 0 |
| substr calls | 83 / 24 | 80 / 22 |
| substr with explicit integer length syntax | 51 / 14 | 50 / 14 |
| substr with literal zero offset | 36 / 8 | 36 / 8 |
| bin2hex calls | 61 / 29 | 31 / 6 |

An empty literal inside a cached nonempty constant array may only be constructed
once. A constant-bound local can also already have its declaration eliminated.
The scanner does not establish how many of these syntax sites produce repeated
allocations. Generated C++ below demonstrates the actual gap in dynamic helpers.

## Allocation-free values for local slots and []

A dynamic local currently starts with `php::Array rows;`, which allocates an
empty HashTable. Assigning a freshly built array immediately releases that first
table. `return []` currently creates both a default result slot and a new empty
Array expression. Even `rows = []; rows[] = value` pays for two empty tables
before the first append can use its table.

Some captured array temporaries already use an immutable empty value through
`initializeEmptyArrayValueSlot()`. This finding covers ordinary local/result slots and
empty literals still missed by that path. It does not reopen general result-type
inference or change PHP's argument/value evaluation order.

The external audit SDK adds two explicit factories with private native tags:
`Array::emptyValue()` initializes Zend's shared immutable empty value;
`Array::adoptArray()` takes ownership of a fresh table without conversion checks.
The native tags add no object fields. Global `Array()` stays unchanged: existing
SDK algorithms may write directly into its fresh mutable table. Future production
helpers belong in PHPX, with ownership explicit; generated code should call them.

Generic Variant/zval conversion constructors were tried first but retained
materialization/validation overhead. Their runs are preserved in external
`preliminary/`, `variant-construction/` and `checked-zval-construction/` directories.
Final results below use the explicit native factories, not those initial trials.

PHP 8.5.1 Release NTS, verified OPcache enabled/JIT disabled; Release PHPX,
GCC 11.4 `-O2`, no LTO. A four-CPU, 4 GiB/zero-swap independent container executes
one native compile/link task at a time. Runs are pinned to CPU 2 on a shared host.
Each process warms 1,000 iterations then measures one million. Ten rounds rotate
engines; round zero is discarded. Values below are CPU medians, excluding startup.
The two complete mixed-prototype batches contain **780 matching checksums**.

| Allocation case | Before B ms | Prototype B ms | Zend B ms | Reduction A / B | Prototype B vs Zend |
| --- | ---: | ---: | ---: | ---: | ---: |
| Dynamic packed local | 71.639 | 50.339 | 63.589 | 19.31% / 29.73% | -20.84% |
| Empty local then append | 56.497 | 42.339 | 56.188 | 22.20% / 25.06% | -24.65% |
| Empty-return/count loop | 39.881 | 20.664 | 2.930 | 52.16% / 48.19% | +605.26% |

Versus Zend is `(prototype / Zend - 1) * 100`: **positive means slower**.
Reduction is `(1 - prototype / before) * 100`; ranges are not throughput ratios.
The empty-return/count row is not a pure allocation comparison against Zend:
OPcache's dumped optimized opcodes fold `count(eighthEmpty())` to zero and remove
the call/count from that loop. The remaining TypePHP gap is therefore **605.26%
slower (7.05 times the CPU time)** in B, and must not be generalized to dynamic
array-return calls. The dynamic local/append cases retain real data-dependent work.

## array_fill: isolate allocation from the fill algorithm

The first mixed prototype appeared to reduce 256-element fill time by 24.17%,
but rebuilding the helper in a different TU/optimization context changes loop
code generation. That is not reliable evidence for allocation elimination alone.

A stricter experiment uses the **same baseline executable** with separately
preloaded old/new `php::fn::array_fill` definitions. Both DSOs use identical GCC
`-O3 -DNDEBUG -fPIC -std=c++17` flags and SDK headers. Dynamic-loader binding logs
verify the intended symbol, and both variants preserve the semantic probe.
Two batches per experiment contain 240 checksums; all 480 match.

Allocation-only differences keep the existing fill loop and remove the redundant
empty result table (and return the shared empty value for count zero):

| Count | Reduction A / B | Prototype B vs Zend |
| --- | ---: | ---: |
| 0 | 30.80% / 22.94% | -28.04% |
| 8 | 17.54% / 16.85% | +9.31% |
| 64 | 6.35% / 14.42% | +54.20% |
| 256 | -4.85% / 2.57% | +91.81% |

For 256 elements the allocation-only gain is inconsistent and small. The larger
problem is repeated `unwrap_ptr()` and `ZVAL_COPY` reference-count handling in
every iteration. PHP 8.5.1 adjusts a refcounted fill value once for all copies,
then copies its value into each packed slot. See the version-pinned
[Zend implementation](https://github.com/php/php-src/blob/php-8.5.1/ext/standard/array.c#L2632).

The bulk prototype combines native result adoption with one source snapshot,
one `GC_ADDREF_EX` when applicable, and value-only packed writes. The nonzero
start-index branch retains the existing SDK algorithm. It keeps count/range
errors and reference, array COW and shared-object behavior. This is an SDK loop
optimization, not a new dynamic argument mechanism.

Same-binary, same-flags bulk results:

| Count | Before B ms | Bulk B ms | Zend B ms | Reduction A / B | Bulk B vs Zend |
| --- | ---: | ---: | ---: | ---: | ---: |
| 0 | 30.971 | 21.609 | 34.007 | 30.66% / 30.23% | -36.46% |
| 8 | 72.736 | 51.153 | 57.161 | 29.01% / 29.67% | -10.51% |
| 64 | 189.975 | 103.849 | 101.571 | 48.76% / 45.34% | +2.24% |
| 256 | 611.532 | 314.044 | 295.726 | 48.19% / 48.65% | +6.19% |

This supports prioritizing the fill loop rather than claiming all improvement
comes from one avoided allocation. The remaining Zend gaps are explicitly
**2.24% at 64 elements and 6.19% at 256 elements** in batch B. The smaller
8-element case is 10.51% faster than Zend. These are complete measured loops,
not isolated per-instruction costs or whole-application gains.

## Candidates not promoted

| Case | Reduction A / B | Prototype B vs Zend |
| --- | ---: | ---: |
| Ordinary integer-length substr | 8.79% / 9.95% | -22.51% |
| Tail substr | 11.73% / 9.31% | -9.94% |
| Whole-value substr reuse, noninterned input | 33.21% / 29.07% | -19.01% |
| bin2hex, 16 bytes | 43.82% / 39.69% | +8.06% |
| bin2hex, 128 bytes | -13.08% / -18.92% | +58.73% |
| Unchanged scalar control | -8.14% / -2.37% | -98.22% |

Ordinary substring gains are too small for priority. Whole-value reuse applies
only when the complete input is returned; literal offset zero is not proof of
that runtime condition. An initial unconditional reuse failed the COW probe:
PHPX String::offsetSet uses SEPARATE_STRING without first detaching interned
strings. The safe final prototype retains copying for interned inputs. This
existing writable-string gap is not fixed by this audit and blocks unrestricted
reuse; the failed probe is preserved.

The 16-byte bin2hex prototype is faster than its baseline but remains 8.06%
slower than Zend in B. Its 128-byte case regresses 18.92%, with 58.73% more CPU
time than Zend. After the filename filter there are only 31 syntax sites/six in
loops. This prototype is not promoted or presented as a generally faster codec.
Scalar control varies by 8.14% / 2.37% in time (0.025 / 0.008 ms absolute);
its lowering is unchanged and is not counted as an improvement.

## Validation and artifacts

The final semantic fixture contains **360 observations**: 30 array/COW/alias and
payload observations, three error cases, and 327 substring/hex observations.
Type-sensitive canonical JSON comparisons match baseline, mixed prototype,
allocation-only factory, bulk factory and Zend. Cases include scalar/string/
object/array payloads, shared empty seeds, source references, negative keys,
count/key overflow errors, all byte values, binary substrings and extreme
integer offsets/lengths. No production regression suite is claimed for these
audit-only candidates; broader SDK and compiler checks remain necessary before
shipping either change.

Failed prototype include/path attempts and the unsafe string-reuse probe are
retained. No interrupted or failed attempt is counted as passing. Native builds
were serial; cgroup peak was 451,686,400 bytes and all OOM counters stayed zero.
Raw JSON/TSV, SDK header variants, binaries, opcodes, assembly and logs are in
`/tmp/typephp-hotpaths-20261130/eighth-audit`, outside Git.

## Reproduction

Generate an external source manifest with `benchmark/create-source-manifest.php`,
then run this directory's `scan.php MANIFEST OUTPUT.json`. Store usage.json in
WORK alongside the staged phpx85nts SDK. All native build-producing commands
must run serially inside the authorized container with matching Release inputs:

```sh
php -n bin/tpc.php benchmark/eighth-hotpaths/project.yml --job 1 -O2 --no-progress --no-color --output WORK/before --build-dir WORK/build > WORK/build.log 2>&1
python3 benchmark/eighth-hotpaths/build-prototype.py WORK/build.log WORK/prototype
TYPEPHP_BENCH_CPU=2 bash benchmark/eighth-hotpaths/measure.sh WORK/before WORK/prototype/prototype /opt/php-8.5-nts/bin/php > WORK/samples-a.tsv
# Repeat into samples-b.tsv.
python3 benchmark/eighth-hotpaths/summarize.py WORK
python3 benchmark/eighth-hotpaths/build-factory.py WORK
bash benchmark/eighth-hotpaths/measure-factory.sh WORK after
# The original run's allocation-only files are factory-a.tsv / factory-b.tsv.
bash benchmark/eighth-hotpaths/measure-factory.sh WORK bulk
python3 benchmark/eighth-hotpaths/summarize-factory.py WORK
```

`build-prototype.py` copies SDK headers into WORK, adds only explicit native
factories, and drops the old PCH so the new declaration is visible. It never
modifies the installed SDK or production PHPX. Use a cold/forced build log with
actual compiler commands.

Build and measure the isolated factory variants with the same baseline executable:

```sh
python3 benchmark/eighth-hotpaths/build-factory.py WORK
bash benchmark/eighth-hotpaths/measure-factory.sh WORK after
bash benchmark/eighth-hotpaths/measure-factory.sh WORK bulk
python3 benchmark/eighth-hotpaths/summarize-factory.py WORK
```

Prepare and build a separate semantic project, then collect before/prototype/
Zend output plus LD_PRELOAD=factory variants into the names consumed below:

```sh
python3 benchmark/eighth-hotpaths/prepare-semantics.py WORK/semantics
# Build WORK/semantics/project.yml, then build-prototype.py its cold build.log.
# Save before.json, prototype.json and zend.json (the PHP runner is run.php).
# Run the same semantic before binary with fill-after.so and fill-bulk.so,
# saving factory-after.json and factory-bulk.json.
python3 benchmark/eighth-hotpaths/compare-semantics.py WORK/semantics
```

## Production implementation (2026-12-02)

The compiler now uses `php::Array::emptyValue()` for ordinary array local/result
slots and empty literals. PHPX keeps its mutable default constructor, adds an
explicit immutable-empty factory and an owned-table adoption factory, and uses
one dereference and one bulk refcount increment in packed `array_fill()`. The
nonzero-start insertion path is unchanged. No substring or hex prototype was
promoted.

The final two production batches use the current PHPX checkout (5333969) plus
this patch. The baseline is the preserved previous benchmark executable and SDK
installation, selected explicitly through `LD_LIBRARY_PATH`; the after SDK also
contains the existing committed PHPX fixes. These are version comparisons, not
an isolation of every SDK change. The earlier identical-binary DSO experiments
above separately establish the packed-fill mechanism's benefit.

Both batches use PHP 8.5.1 Release NTS, OPcache on/JIT off, GCC 11.4 `-O2`
(SDK Release), CPU affinity 2 in the four-core/4 GiB container, ten rotating
rounds, 1,000 warmup operations and one million measured operations per sample.
Round zero is discarded; values below are process-CPU medians. All **780 sample
checksums** and **360 type-sensitive observations** match before/after/Zend.
The earlier intermediate measurements used a partially outdated SDK; they are
retained externally and are superseded by this table.

| Operation | Before B ms | After B ms | Zend B ms | Time reduction A / B | After vs Zend B |
| --- | ---: | ---: | ---: | ---: | ---: |
| Local packed array | 53.615 | 43.313 | 54.247 | 17.27% / 19.21% | -20.16% |
| Empty return plus count | 35.564 | 15.982 | 2.968 | 55.68% / 55.06% | +438.48% |
| Empty array then append | 45.737 | 36.033 | 45.830 | 22.30% / 21.22% | -21.38% |
| Fill count 0 | 26.676 | 18.302 | 29.257 | 33.64% / 31.39% | -37.44% |
| Fill count 8 | 68.998 | 47.894 | 52.170 | 32.61% / 30.59% | -8.20% |
| Fill count 64 | 167.924 | 91.186 | 96.277 | 46.48% / 45.70% | -5.29% |
| Fill count 256 | 536.710 | 278.350 | 270.766 | 47.32% / 48.14% | +2.80% |

Negative Zend differences mean less CPU time. The 256-element fill remains
**2.80% slower** than Zend in B (0.77% in A), close to parity on this shared
host. The empty-return/count case takes **5.38x** Zend's CPU time; OPcache folds
that call/count to zero, so it is not an allocation-only comparison. These are
microbenchmarks; whole-application gains have not been measured.

Unmodified operations remain as controls. Substring times decline 3.83–7.08% in
A and 3.70–5.67% in B; these are not substring optimization claims. Hex-16 moves
-0.84% / +3.73% in time reduction; hex-128 improves 1.03% / 1.81%. Scalar control
regresses from 0.292 to 0.503 ms in B (**+72.26%, +0.211 ms per million
operations**). Its loop body is unchanged, but the containing function's array
slot initializer and SDK/header inputs differ; optimizer/layout effects have
not been isolated. This measured control regression is not counted as a gain.
Interpret near-parity results with these controls and the two-batch spread.

Validation against the current SDK:

- PHPX array suites: 36/36 on PHP 8.5 NTS and 36/36 on PHP 8.4 Debug ZTS.
- Compiler PHPUnit: 3,797 tests, 12 skips, no failures; 69 existing warnings and
  40 deprecations remain. The initial two Python code-text expectations were
  updated; MCP timeout tests pass under the existing child-subreaper wrapper.
- Bootstrap: 196 translation units built; signature regressions passed.
- Bootstrap compiler: 65/65 array PHPTs, including operand snapshots and the CI
  scalar-offset failure. PHP 8.4 ZTS: four targeted PHPTs passed.
- Nano: 359 supported observations match Zend. The extra
  `array_fill(PHP_INT_MAX, 2, ...)` error probe aborts without a Zend frame on the
  existing, unchanged overflow-error path; it is recorded as a limitation, not
  a passing test. Embed's complete 360-observation fixture passes.
- Three extra old `tests/std/array` fixtures fail identically with the preserved
  pre-change compiler/header/library: float-to-int weak coercion, fixed-string
  references and an outdated large-allocation diagnostic expectation. They are
  outside the CI `tests/compiler` suite; no compatibility changes were made.

TypePHP CI's `scalar-offset-write.phpt` incorrectly required an Error for
`false[]`; PHP promotes false to an array with a deprecation. The invalid bool
case now uses true. Both local PHP versions pass. PHPX's latest remote run was
already green; its older Windows `basic_globals_id` failure was fixed in
564a73e. These local changes have not been pushed or remotely rerun.

Raw JSON/TSV, SDK snapshots, binaries and failed-attempt logs are outside Git in
`/tmp/typephp-hotpaths-20261130/eighth-opt`. Peak cgroup memory was 2,447,114,240
bytes; all OOM counters remained zero. Native builds stayed serial.

Reproduce after preserving a baseline binary and its SDK library, building an
ordinary after executable with `-O2`, and preparing wrappers selecting each
preserved SDK library:

```sh
TYPEPHP_BENCH_CPU=2 bash benchmark/eighth-hotpaths/measure.sh WORK/before-run.sh WORK/after-run.sh /opt/php-8.5-nts/bin/php > WORK/samples-a.tsv
# Repeat into samples-b.tsv. The historical "prototype" label now denotes after.
python3 benchmark/eighth-hotpaths/summarize-production.py WORK
```

The summary script expects `WORK/after`, `WORK/before-phpx/{include/phpx.h,lib/libphpx.so}`,
`WORK/../eighth-audit/before`, and `WORK/performance-phpx/{include/phpx.h,lib/libphpx.so}`
for hashes. JSON output is generated only in the external work directory.
Historical prototype builders require the preserved pre-change SDK; do not add
their factory declarations a second time to a production SDK.
