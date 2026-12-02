# Scalar writes and mixed numeric operations audit

Generated JSON data is kept locally or as CI artifacts and is not tracked in
Git. Historical summaries below describe the recorded runs; their original
reports can be retrieved from Git history.

Original audit baseline: Compiler `5173db1d`, PHPX `1965a42`. The first sections
retain the source-frequency audit and benchmark-only C++ prototypes. Completed
implementation, actual gains and validation are recorded under
[Production optimization](#production-optimization-2026-12-01). Prototype
measurements are historical candidates, not whole-application gains.

The audit prioritized using the existing primitive overloads for mixed
numeric operations and reducing mutable bool/float property-store overhead.
Pure String interpolation is a separate compiler-focused opportunity. Ordinary
integer-consuming array reads and integer-only property stores remain deferred.

## Frequency and scope

[scan.php](scan.php) re-parses the same 757-file manifest used by the preceding
audit: 534 application files (shop, PAL, RA2) and 223 compiler files. All files
parse successfully. Current contents are fingerprinted in
`usage-x86_64.json` (local report). A function starts a new lexical loop
context. Counts include loop headers; they are syntax frequencies, not runtime
profiles or proof that each site has eligible C++ storage.

To scan a fresh checkout from the repository root:

```sh
php benchmark/create-source-manifest.php /tmp/typephp-sources.json compiler=src
php benchmark/fifth-hotpaths/scan.php /tmp/typephp-sources.json /tmp/fifth-usage.json
```

Production summaries consume an explicit baseline report and write their results
outside the source directory:

```sh
python3 benchmark/fifth-hotpaths/summarize-production.py /tmp/fifth-work /tmp/baseline-report.json /tmp/fifth-work/artifacts
```

| Syntax or conservative subset | Applications | In loops | Compiler | In loops |
|---|---:|---:|---:|---:|
| Ordinary property assignments | 3,301 | 569 | 1,113 | 135 |
| `$this` writes to locally declared mutable bool fields, outside constructors | 183 | 18 | 39 | 1 |
| Same subset, float fields | 139 | 15 | 0 | 0 |
| Same subset, int fields | 506 | 80 | 28 | 0 |
| Array value arithmetic/loose comparison with a numeric literal | 110 | 53 | 0 | 0 |
| Explicit integer cast of a simple array-variable element | 3,324 | 1,705 | 9 | 3 |
| String interpolation | 0 | 0 | 1,080 | 336 |
| Interpolation with at least three parts, only text/variables | 0 | 0 | 697 | 202 |
| Named `instanceof` | 5 | 5 | 2,483 | 614 |
| Array compound assignments | 35 | 22 | 11 | 6 |

The declared-field subset excludes readonly/static/hooked properties, Native
classes and constructor bodies. It does not cover inherited field declarations,
alias receivers or typed parameters. It also does not prove the RHS's native
ABI. The numeric-literal subset is purely syntactic and can include already-native
cases. Only an actual lowering/storage check establishes eligibility. It does
not establish that every one of the 8,342 general arithmetic/comparison nodes
would benefit.

## Generated code and candidate mechanisms

[Generated before/prototype excerpts](generated-paths.txt) show all substitutions.

1. **Mixed numeric arithmetic/comparison.** Current lowering explicitly wraps
   both sides: `(php::Var(value)) + (php::Var(delta))` or the corresponding
   comparison. This blocks PHPX's existing inline primitive overloads. The
   prototype retains the LHS value snapshot and passes the proven native
   Int RHS directly. Integer/double payloads can use the existing checked
   arithmetic/comparison path; strings, bools, nulls, arrays and other types
   retain the existing fallback. Production work should select this using the
   actual lowered C++ ABI, preserve operand order, and keep bool, reference,
   widening and unknown storage cases under their proper contracts. Initially
   restrict the scope to the already-supported RHS overloads; do not treat
   reverse subtraction/division or arbitrary dynamic calls as equivalent.

2. **Declared mutable scalar stores.** Current named typed stores already use
   `box.attr(offset, Update) = value`. There is no repeated property-name hash
   lookup to remove in this case. The candidate removes the indirect Variant
   view and its general assignment work when an exact standard receiver owns
   an initialized matching primitive slot. It retains the original write on
   reference/uninitialized slots or nonmatching receivers. The bool case is
   the strongest; float is smaller but consistent, while int-only benefit
   varies from 4.46% to 10.39% across the two final batches. Any production
   implementation belongs in PHPX `.cc`, with declaration/scope proof and
   reference, readonly, hook, inheritance, lazy-object and reentry regression
   coverage. The prototype's known public mutable fields are a narrower domain.

3. **Compiler-focused String interpolation.** Three typed String variables in
   `"$first:$second:$third"` still use general `php::concat({...})`, unlike the
   already-optimized binary concat lowering. The prototype reuses the existing
   `concatStrings()` ABI with proven addressable String operands. This removes
   Variant operand boxing and the helper's auxiliary vector; the result String
   allocation remains. Production lowering must preserve expression snapshots,
   conversion order and literal-temporary handling. The application corpus
   contains no interpolation, so this is not presented as an application-wide
   high-frequency claim. The compiler has 697 simple syntactic candidates;
   their complete String-storage eligibility still needs proof.

## Measurements

PHP 8.5.1 Release/NTS, PHPX Release, GCC 11.4 `-O2` C++17, no LTO. Zend has
OPcache enabled and JIT disabled. Both executables use the same PHPX/PHP
libraries. Builds and measurements are serial in the independent 4 GiB,
no-extra-swap, one-CPU container; benchmark processes are pinned to logical
CPU 2 on a shared i7-8700K host.

Two consecutive batches use the **same binaries**. Each case runs one million
iterations, with 1,000 warm-up iterations per process. Ten rounds rotate engine
order; round zero is discarded. Values are medians of nine process CPU times
(user + system), excluding startup. Wall times are also retained. Each batch
has 450 samples; all **900 checksums match** across baseline, prototype and Zend.

The array-read, property-write and raw-instanceof prototype helpers use GCC
`noipa`: no inlining, cloning or interprocedural specialization. Separate helper
symbols are checked in the object file; GCC cold-path outlining is allowed.
Existing primitive operators remain inline because that is their actual PHPX
implementation. String interpolation uses the existing exported concat API.
Thus helper experiments include a library-call boundary, but remain prototypes
compiled at O2 rather than a completed O3 PHPX implementation.

The table uses batch B's CPU times and Zend comparison. Each reduction column
is calculated within its own batch; no ratio mixes independent batches.
Positive `vs Zend` means TypePHP takes more CPU time:

| Case | Current B ms | Prototype B ms | Zend B ms | Reduction A | Reduction B | Prototype B vs Zend | Wins B / 9 |
|---|---:|---:|---:|---:|---:|---:|---:|
| `read_literal` | 29.101 | 27.364 | 22.267 | 5.74% | 5.97% | +22.89% | 7 |
| `read_string` | 32.817 | 30.308 | 25.874 | 8.09% | 7.65% | +17.14% | 9 |
| `read_integer` | 27.383 | 25.530 | 22.818 | 9.24% | 6.77% | +11.89% | 8 |
| `read_mixed_payload` | 45.224 | 45.263 | 34.989 | -3.36% | -0.09% | +29.36% | 3 |
| `store_integer` | 13.808 | 12.373 | 30.907 | 4.46% | 10.39% | -59.97% | 8 |
| `store_float` | 15.594 | 13.461 | 36.938 | 17.26% | 13.68% | -63.56% | 9 |
| `store_boolean` | 14.690 | 11.303 | 45.295 | 21.60% | 23.06% | -75.05% | 9 |
| `mixed_add` | 24.425 | 18.368 | 21.581 | 26.05% | 24.80% | -14.89% | 9 |
| `mixed_add_edge` | 40.516 | 39.315 | 35.772 | 4.03% | 2.96% | +9.90% | 7 |
| `mixed_less` | 19.983 | 15.041 | 24.382 | 23.15% | 24.73% | -38.31% | 9 |
| `mixed_less_edge` | 31.910 | 32.891 | 35.887 | 0.24% | -3.07% | -8.35% | 1 |
| `array_less` | 44.082 | 38.900 | 29.232 | 9.46% | 11.76% | +33.07% | 9 |
| `interpolation` | 94.666 | 67.379 | 60.190 | 22.79% | 28.82% | +11.94% | 9 |
| `instanceof` | 17.606 | 15.614 | 23.092 | 11.72% | 11.31% | -32.38% | 8 |
| `scalar_control` | 0.318 | 0.501 | 14.185 | -66.67% | -57.55% | -96.47% | 1 |

`read_mixed_payload` includes numeric strings, null and float values.
`mixed_add_edge` adds those plus bools; `mixed_less_edge` additionally includes
an array and a nonnumeric string. Mixed arithmetic's 24.80% reduction on numeric
integer payloads shrinks to 2.96% on the edge workload. Heterogeneous comparison
is 3.07% slower in batch B. The array-plus-comparison workload improves 11.76%
but still takes 33.07% more CPU time than Zend. These limits must accompany
any future claim about mixed operations.

The scalar control's absolute baseline/prototype difference is 0.18–0.20 ms,
though its percentage looks large. Its generated function is unchanged; keep
this layout/shared-host observation rather than attributing every difference
to a helper. Intermediate screening batches and the failed cached-log
preparation attempt are retained under
`/tmp/typephp-hotpaths-20261130/fifth-audit/`. They are not mixed into the final
statistics. The final helper/header and generated-source fingerprints are in
`results-x86_64.json` (local report).

## Deferred work

- Ordinary array integer reads are frequent, but the final library-boundary
  prototype saves only 5.97% / 7.65% / 6.77% for literal-string / variable-string /
  integer keys. The mixed-payload workload has no reliable improvement. Keep
  the missing-key diagnostics and mixed conversion paths; do not add a broad
  runtime specialization for these results alone.
- Integer-only property stores have a large syntax count but only a 4.46–10.39%
  reduction. Prioritize bool/float before expanding this scope.
- `instanceof` improves 11.31% in batch B, but has only five application sites.
  It is a possible later compiler profile target, not a current application
  priority. Its class-entry lookup already uses the persistent registry.
- Array compound assignments have only 35 application sites. Native integer
  `abs()` already has an inline overload; floor has only 45 sites / 4 in loops.
  Neither is promoted based on code length or a hypothetical boxing cost.
- Previously deferred membership, foreach, native result-storage, nested-read,
  dynamic keyed-array construction and match edge cases remain deferred.

## Reproduction

Use the previously authorized capped serial container. The following are
**inside-container** commands, with matching PHP_HOME/PHPX_HOME/library paths
and serial job environment already configured. Choose a fresh build directory
so the verbose log contains its compile command; retain that log for later
prototype rebuilds. The builder rejects a cached build log without the command.

```sh
php bin/tpc.php benchmark/fifth-hotpaths/project.yml --job 1 -O2 --no-progress --output /tmp/fifth-audit-baseline --build-dir /tmp/fifth-audit-build > /tmp/fifth-audit-build.log 2>&1
python3 benchmark/fifth-hotpaths/build-prototype.py /tmp/fifth-audit-build.log /tmp/fifth-audit-prototype
TYPEPHP_BENCH_CPU=2 bash benchmark/fifth-hotpaths/measure.sh /tmp/fifth-audit-baseline /opt/php-8.5-nts/bin/php /tmp/fifth-audit-prototype/prototype > /tmp/fifth-audit-a.tsv
TYPEPHP_BENCH_CPU=2 bash benchmark/fifth-hotpaths/measure.sh /tmp/fifth-audit-baseline /opt/php-8.5-nts/bin/php /tmp/fifth-audit-prototype/prototype > /tmp/fifth-audit-b.tsv
```

The native prototype builder reuses the baseline compile/link flags, include
paths, PCH, untouched objects and libraries; only the benchmark object changes.
`--prepare-only` emits candidate C++/commands without compiling. Running it with
the final script reproduces the measured prototype source byte for byte.
The workload sources, scripts and Python builder pass syntax checks; formal
Compiler/PHPX tests are not changed by this audit. Container peak was
360,988,672 bytes with zero OOM/OOM-kill events.

Raw final data: [batch A](samples-a.tsv), [batch B](samples-b.tsv).

## Production optimization (2026-12-01)

The sections above retain the original audit and prototypes. Production changes
now implement mixed arithmetic/relational comparisons and bool/float property
stores. The formal measurements below supersede prototype estimates for these
paths. Integer stores, ordinary array integer reads, interpolation and
`instanceof` remain unchanged controls.

Compiler selects existing primitive overloads only when actual RHS storage is
proven native: integer RHS for `+`, `-`, `*`; integer/float RHS for `<`, `<=`, `>`,
`>=`. It retains the LHS value capture and existing operand evaluation points.
Equality, division, unknown/reference RHS and arbitrary-precision storage keep
their existing lowering. Bigint/decimal literals still select their own numeric
APIs; ordinary explicitly typed parameters can retain native storage in those
files. PHPX additionally handles double arithmetic with integer RHS and compares
null/bool payloads with numbers as booleans, including negative numbers and NaN.
Nonnumeric comparisons use a plain scalar zval in `variant.cc`, preserving Zend
coercion, notices and exceptions without an owning RHS Variant.

Property stores require a proven accessible, mutable, non-nullable declaration
without hooks and a simple native scalar RHS, including integer-to-float writes.
Compiler keeps existing visibility/type checks and excludes readonly, static,
nullable, hooked, native C++ fields, reference receivers and complex RHS values.
The shared implementation lives in `typephp_property.cc`; the header contains
only API declarations. Exact standard receivers with initialized matching scalar
slots and zero property flags write directly. Subclasses, references,
uninitialized slots, custom handlers and lazy objects use Zend's scoped write
handler. The helper returns the assigned scalar for value-producing assignments.
Cold name resolution/exception cleanup lives in a separate function; inspection
confirms that the successful bool store no longer creates a stack frame.

Both batches use the same original/new binaries, identical workload source and
`-O2` flags. Each binary loads its matching PHPX library: the old library was
preserved before rebuilding. Same Release/NTS PHP 8.5.1, OPcache on/JIT off,
CPU affinity 2, capped serial container, million iterations, 1,000 warmup calls,
ten rotating rounds and nine retained process-CPU medians per batch. All 900
checksums match. Positive relative-to-Zend numbers mean **more CPU time**:
`(after / Zend - 1) * 100`; reduction is `(1 - after / before) * 100`.

| Workload | Before ms | After ms | Zend ms | Reduction A / B | After vs Zend (B) |
|---|---:|---:|---:|---:|---:|
| mixed integer payload: add | 24.293 | 18.282 | 21.411 | 29.27% / 24.74% | -14.61% |
| mixed integer payload: compare | 20.413 | 15.853 | 24.430 | 16.59% / 22.34% | -35.11% |
| bool property store | 14.217 | 13.741 | 46.116 | 3.39% / 3.35% | -70.20% |
| float property store | 15.547 | 14.154 | 38.471 | 8.22% / 8.96% | -63.21% |
| heterogeneous mixed: add | 41.493 | 40.387 | 39.973 | 10.66% / 2.67% | +1.04% |
| heterogeneous mixed: compare | 31.021 | 26.164 | 37.379 | 18.27% / 15.66% | -30.00% |
| array read + compare | 53.158 | 42.847 | 31.369 | 10.84% / 19.40% | +36.59% |

The heterogeneous samples include numeric strings, bool/null, floats, arrays
and nonnumeric strings as applicable. Their first implementation regressed;
retaining plain-zval fallback and adding proven double/bool/null handling
restores gains in both final batches. Heterogeneous addition remains 1.04% slower
than Zend in batch B; array-read-plus-compare remains 36.59% slower.

Bool stores improve only about 3.4%, substantially below the static-call audit
prototype. Float stores improve 8.22–8.96%. Full declaration/slot checks, the
shared-library boundary and generated code layout differ from the prototype;
these measurements do not isolate each factor. Keep the two stores sharing one
implementation rather than expanding integer-only stores on this evidence.
Unchanged interpolation is 2.08% slower and `instanceof` 14.30% slower in batch B;
scalar control moves from 0.303 to 0.501 ms. These controls expose host/layout
variation. No claim of universal or whole-application gains follows from this
microbenchmark, and every control result is retained in the JSON/raw samples.

Validation: 21 PHPX native tests; 153 operator/property PHPTs plus a separate
floating-boundary PHPT; full PHP 8.5 unit suite and compiler bootstrap/signatures;
Nano standalone link/execution; PHP 8.4 targeted tests and property/variant source
syntax checks. Exact final counts and logs are in
`optimized-validation.json` (local report).

Production data: `optimized-results-x86_64.json` (local report),
[batch A](optimized-samples-a.tsv), [batch B](optimized-samples-b.tsv),
[generated paths](optimized-generated-paths.txt).
Both Compiler and PHPX changes are required; publish PHPX before a Compiler-only
commit so CI/source-composed Nano receives the new APIs.

Inside the same guarded, serial container, with matching runtime library paths:

```sh
# Preserve the baseline binary and its libphpx.so before rebuilding PHPX.
php bin/tpc.php benchmark/fifth-hotpaths/project.yml --job 1 -O2 --no-progress --output /tmp/fifth-after --build-dir /tmp/fifth-after-build
TYPEPHP_BENCH_CPU=2 bash benchmark/fifth-hotpaths/measure-production.sh /tmp/fifth-before /tmp/fifth-before-lib /tmp/fifth-after "$PHPX_HOME/lib" /opt/php-8.5-nts/bin/php > /tmp/fifth-production-a.tsv
```

`measure-production.sh` uses separate old/new library paths. The summary script
expects the retained work-directory layout and verifies all rounds/checksums
before writing the result artifacts.
