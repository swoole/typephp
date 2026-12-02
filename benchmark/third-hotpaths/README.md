# Third hotpath audit

Generated JSON data is kept locally or as CI artifacts and is not tracked in
Git. Historical summaries below describe the recorded runs; their original
reports can be retrieved from Git history.

Baseline Compiler: `6640ae9f` (literal array caching and constant-prefix folding
committed). PHPX: `863a57f`. This audit adds benchmark-only C++ prototypes;
compiler and PHPX production sources are unchanged.

The next priorities are dynamic packed-array construction and proven-string
concatenation. Literal scalar strict comparisons are a smaller third candidate.
The earlier membership, foreach, native result-storage and nested-read work
remains outside this audit's optimization scope.

## Frequency and eligibility

The AST scan reuses the same application-source manifest as the preceding audit:
534 application files (shop 4, PAL 76, RA2 454) and 223 compiler files. All 757
files parse. Vendor, generated code and tests are excluded by the manifest.
Loop counts are lexical occurrences, not runtime execution frequencies.

| Pattern | Application sites | In loops | Compiler sites |
| --- | ---: | ---: | ---: |
| Runtime nonliteral packed arrays | 987 | 328 | 532 |
| Three-or-more-part concatenation | 245 | 91 | 2196 |
| Strict comparisons with a string literal | 1828 | 837 | 1432 |
| Strict comparisons with an integer literal | 2720 | 913 | 387 |

Counts are syntax upper bounds. The packed-array row excludes syntactically pure
literals, defaults, properties/constants, explicit keys, references and unpacking.
Its dynamic payloads include types beyond the integer payload measured here.
String concatenation requires proof of actual C++ String storage before using
borrowed strings. Of the 245 application chains, 57 contain only variables and
string literals; even these require type proof. Other chains can qualify after
their expressions have produced proven String snapshots, but this scan does not
establish that eligible subset.

Most native integer comparisons already use direct C++ operators. There are only
49 application integer-literal comparisons directly against array reads; the
2720 total must not be presented as newly optimizable sites. String-literal
comparisons against array reads occur 349 times, including 262 inside loops.
The string cases therefore matter when evaluating the comparison candidate.

The scan and per-file fingerprints are retained in
`usage-x86_64.json` (local report). To scan a fresh checkout, generate an external
manifest for the desired source trees (commands run from the repository root):

```sh
php benchmark/create-source-manifest.php /tmp/typephp-sources.json compiler=src
php benchmark/third-hotpaths/scan.php /tmp/typephp-sources.json /tmp/third-usage.json
```

## Generated code and removable work

Dynamic packed construction currently produces an `ArrayList` of Variant
values. `Array::copyFrom(const ArrayList &)` calls `append()` for each item;
each append enters the normal separation and next-index insertion path even
though the constructor's array is fresh. The prototype preallocates packed
storage and copies those same values with one `ZEND_HASH_FILL_PACKED` traversal.
Existing parameter/return temporary storage is retained. Production work should
begin in PHPX `src/core/array.cc`, preserving value capture, references, COW,
capacity handling and exception safety for all supported payload types.

Three-part concatenation already uses a merged `php::concat({left, ":", right})`
call. The runtime still copies operands into Variants, allocates a
`std::vector<zend_string *>`, converts each value through `zval_get_string()`,
copies the bytes, and releases conversion references. The prototype accepts
borrowed proven Strings in a fixed stack pointer array, calculates lengths,
allocates the result once and copies the bytes. This combines removal of the
heap pointer buffer and dynamic conversion/ownership work; this experiment does
not assign separate percentages to those costs. A production helper belongs in
PHPX, with the compiler choosing it only from proven C++ storage and retaining
ordered evaluation and operand snapshots. Object/string coercion paths need
their existing conversion and exception behavior.

Strict comparisons such as `mixedValue === 7` and `stringValue === 'player'`
still call the exported `php::same(const Variant &, const Variant &)`, which
then calls Zend's general identity operation. An integer RHS also needs a
Variant wrapper. The prototype unwraps the left value once, checks its exact
type, then compares the native integer or binary string. Strings preserve NUL
bytes and type identity; native numeric strict comparisons already optimized
by the compiler are outside the candidate. A production implementation needs
coverage for references, indirect values, both operand orders, side effects
and all scalar literal types before widening this prototype's scope.

Exact baseline excerpts are in [generated-paths.txt](generated-paths.txt).
The audit-only implementations are [prototypes.h](prototypes.h). They are
substituted into the generated benchmark translation unit, without modifying
the SDK, PHPX library or production compiler.

## Measurements

PHP 8.5.1 Release/NTS; PHPX Release `-O3`; GCC 11.4, generated code `-O2`, no
LTO. Intel i7-8700K, logical CPU 2, shared Linux host. All builds and runs are
serial inside the authorized independent container, with 4 GiB hard memory,
no extra swap and one CPU. Zend uses OPcache with JIT disabled.

Each process warms up 1000 calls. Ten rounds rotate before/prototype/Zend
order. Discard round zero and compare nine process CPU-time medians for one
million iterations; wall time is retained too. Startup is excluded. All 510
final samples pass checksums. The separate initial 340-sample screen is kept
as a historical run and is not mixed into these percentages.

| Candidate | Current ms | Prototype ms | Zend ms | Prototype CPU time reduction | Prototype time vs Zend |
| --- | ---: | ---: | ---: | ---: | ---: |
| Dynamic packed array | 81.888 | 64.177 | 61.905 | 21.63% | +3.67% |
| Three proven Strings | 102.514 | 63.583 | 54.280 | 37.98% | +17.14% |
| Proven string vs string literal | 22.054 | 18.510 | 29.107 | 16.07% | -36.41% |
| Mixed value vs integer literal | 21.433 | 16.096 | 25.171 | 24.90% | -36.05% |
| Mixed value vs string literal | 18.590 | 16.683 | 27.603 | 10.26% | -39.56% |
| String vs empty literal | 20.540 | 18.843 | 29.838 | 8.26% | -36.85% |

Packed arrays, concatenation, proven strings and mixed-integer comparisons win
all nine paired rounds. The mixed-string and empty-string cases win eight.
The percentage against Zend is `(prototype / Zend - 1) * 100%` for CPU time;
positive means more time. These are audit prototypes, not released compiler
improvements or predicted application-wide speedups. Inlining within this TU
can differ from a future PHPX library implementation.

All controls and rejected cases remain visible:

| Control or rejected case | Current ms | Prototype-build ms | Zend ms | Current time vs Zend |
| --- | ---: | ---: | ---: | ---: |
| `strict_string_control` (`strcmp`) | 21.915 | 22.371 | 39.203 | -44.10% |
| `strict_empty_control` (`strlen`) | 16.355 | 17.156 | 29.486 | -44.53% |
| `strict_mixed_int_control` (type guard) | 16.637 | 17.397 | 27.647 | -39.82% |
| `strict_mixed_string_control` (guard + strcmp) | 20.539 | 20.464 | 34.212 | -39.97% |
| `property_compare` | 26.268 | 26.946 | 38.295 | -31.41% |
| `property_compare_control` (casts) | 19.188 | 18.552 | 42.354 | -54.70% |
| `property_bool` | 14.870 | 14.747 | 29.027 | -48.77% |
| `property_bool_control` (cast) | 14.921 | 15.356 | 29.278 | -49.04% |
| `is_array` | 5.960 | 5.097 | 17.323 | -65.59% |
| `is_array_control` | 5.044 | 5.438 | 18.113 | -72.15% |
| `ord_offset` | 51.862 | 52.691 | 32.511 | +59.52% |

The prototype does not change the controls' target operations. Inlining, code
layout and shared-host effects still change their timings: even `is_array`
changes 14.48%, while its no-check control takes 7.81% more time. These
observations limit attribution of small differences to a particular helper.
Production changes must be measured again rather than importing these numbers.

The first screen found no benefit for a boolean-property cast; both generated
bodies are identical. Its integer-property comparison control has about 26%
less time in the initial screen, but this overlaps the preceding property work and already beats
Zend; defer it behind the two clear remaining gaps. Known-array `is_array`
removal saves less than one millisecond per million calls in this workload,
so defer it too. `ord($s[$i])` remains slower than Zend, but only 31 such sites
occur in the application sample; it is not a priority for this round. String
offsets already reuse Zend's one-character strings, so an allocation-removal
explanation would be incorrect. Low-frequency `sqrt` (5 sites) and further
`match` edge cases also remain excluded.

## Reproduction and validation scope

Build the baseline with `project.yml` using the same Release/NTS PHP and PHPX
SDK, saving the compiler's full stdout/stderr to a log. Keep the exact build
objects and response file. Run all native commands inside the authorized
memory-limited serial build environment.

```sh
php ../../bin/tpc.php project.yml --job 1 -O2 --no-progress > /tmp/third-build.log 2>&1
python3 build-prototype.py /tmp/third-build.log /tmp/third-prototype
TYPEPHP_BENCH_CPU=2 bash measure.sh ./third_hotpaths_audit /opt/php-8.5-nts/bin/php /tmp/third-prototype/prototype > /tmp/third-samples.tsv
```

If the build container has no complete Python installation, run the preparation
step with `--prepare-only` outside it, then run `bash -e commands.txt` inside
the capped build container. Preparation only writes source and command files.
It performs no compilation or linking. The replacement script asserts the
expected generated expressions before replacing them.

The script's two-engine mode omits its third argument. For a short script
check, set `TYPEPHP_BENCH_ITERATIONS=16`; all 510 short three-engine outputs
were also checked. The native builds completed under a 361,234,432-byte
container peak, with no OOM or OOM-kill events.

The prototypes have workload checksum validation, not a production regression
suite. Before shipping, each needs targeted semantic and real-application
validation. Source fingerprints, binary hashes, all medians and limitations:
`results-x86_64.json` (local report). Raw runs:
[screen-samples.tsv](screen-samples.tsv),
[prototype-samples.tsv](prototype-samples.tsv).

## Production implementation and measurements (2026-12-01)

The three candidates above are now implemented in the Compiler and PHPX working
trees. These results measure the production implementation, separately from the
earlier C++ prototypes. The compiler baseline is `6640ae9f`; the candidate uses
the CI repair `22debe5d` plus the uncommitted performance changes. Baseline PHPX
is `863a57f`, with a separate library for the candidate. Both source and library
fingerprints are recorded in `optimized-results-x86_64.json` (local report).

The implementation changes these paths:

- PHPX's `Array(ArrayList)` initializes packed storage and fills it in one batch
  with `ZVAL_COPY`, retaining explicit references and COW. List assignment first
  constructs a replacement, so borrowed buckets in the old array stay alive
  until all operands have been captured. Compiler assignment snapshots and
  evaluation ordering retain their existing behavior.
- PHPX implements `concatStrings()` in `src/core/base.cc`. It borrows live
  Strings, checks the total size, allocates one result and copies its bytes.
  The Compiler selects it for at least three operands with proven C++ String
  storage, retaining the existing evaluation and snapshot machinery. Mixed
  values, native object conversions, unproven property/global/static reads,
  inline literal temporaries and `.=` retain their existing paths. The helper
  removes Variant ownership and pointer-vector allocation from the proven case.
- Small `sameInteger()` and `sameString()` helpers in `phpx_helper.h` unwrap a
  Variant once, check its exact PHP type and compare its native value. The String
  overload compares binary Strings directly. Literal operands on either side
  are covered; `!==` uses the same checks. Existing native primitive shortcuts
  and nonliteral fallbacks remain. Integer widening (`use varint_types`) does
  not use the integer shortcut. The scope covers integer and string literals.

The environment and procedure match the audit: PHP 8.5.1 Release/NTS, PHPX
Release `-O3`, generated C++ `-O2`, GCC 11.4, no LTO; logical CPU 2, shared
i7-8700K host, one-CPU container with 4 GiB memory and no extra swap. Zend uses
OPcache with JIT disabled. Ten rounds rotate before/after/Zend; discard round
zero and report nine CPU-time medians per million iterations. All 510 outputs
pass checksums. **The before executable loads the old PHPX library, and the after
executable loads the new library.** Loader evidence and both library hashes are
retained so runtime-only gains are not accidentally included in the baseline.

| Case | Before ms | After ms | Zend ms | CPU time reduction | After time vs Zend | Paired wins / 9 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `strict_string` | 19.285 | 16.914 | 26.470 | 12.29% | -36.10% | 8 |
| `strict_string_control` | 20.297 | 20.872 | 34.342 | -2.83% | -39.22% | 1 |
| `strict_empty` | 17.725 | 17.056 | 26.425 | 3.77% | -35.46% | 9 |
| `strict_empty_control` | 15.026 | 16.454 | 26.034 | -9.50% | -36.80% | 0 |
| `strict_mixed_int` | 18.494 | 14.343 | 23.148 | 22.45% | -38.04% | 9 |
| `strict_mixed_int_control` | 14.772 | 13.060 | 24.371 | 11.59% | -46.41% | 9 |
| `strict_mixed_string` | 16.553 | 14.619 | 24.416 | 11.68% | -40.13% | 8 |
| `strict_mixed_string_control` | 18.952 | 19.456 | 31.682 | -2.66% | -38.59% | 2 |
| `property_compare` | 23.879 | 24.331 | 34.723 | -1.89% | -29.93% | 2 |
| `property_compare_control` | 17.626 | 17.206 | 39.622 | 2.38% | -56.57% | 5 |
| `property_bool` | 13.188 | 13.864 | 27.869 | -5.13% | -50.25% | 3 |
| `property_bool_control` | 13.462 | 14.497 | 26.233 | -7.69% | -44.74% | 1 |
| `is_array` | 5.555 | 5.649 | 15.882 | -1.69% | -64.43% | 4 |
| `is_array_control` | 4.821 | 4.952 | 16.451 | -2.72% | -69.90% | 3 |
| `concat_three` | 90.890 | 60.703 | 48.632 | 33.21% | +24.82% | 9 |
| `packed_dynamic` | 71.703 | 61.331 | 53.285 | 14.47% | +15.10% | 8 |
| `ord_offset` | 45.651 | 49.736 | 28.123 | -8.95% | +76.85% | 0 |

CPU time reduction is `(1 - after / before) * 100%`; the Zend difference is
`(after / Zend - 1) * 100%`, where positive means more time. Packed construction
and concatenation still take 15.10% and 24.82% more CPU time than Zend. These
are warm microbenchmarks, not end-to-end application measurements.

All controls and deferred cases are included. For example, the unchanged
`strict_empty_control` takes 9.50% more time, `ord_offset` takes 8.95% more,
while `strict_mixed_int_control` takes 11.59% less. Code layout and shared-host
variation affect this build comparison too; these changes are not assigned to
a particular helper. The 3.77% empty-string reduction is especially small
relative to this variation. No overall no-regression or application speedup
claim is made, and no optimization of the deferred paths was added.

Validation uses the actual runtime implementation:

- PHP 8.5 core suite: 3,698 tests / 11,807 assertions, no failures; 69 warnings,
  40 deprecations and 8 skips also occur in the baseline environment.
- PHP 8.4 affected frontend/codegen checks: 70 tests / 232 assertions, passing.
- 58 affected native PHPTs, including the four new fixtures, all pass. New
  expected outputs were independently checked against Release/NTS Zend PHP.
- Five PHPX native tests cover packed references/COW/capacity, list assignment
  borrowing old buckets, binary string ownership, exact scalar types and
  indirect/reference views; all pass.
- Compiler self-build: 195 C++ translation units compiled and linked, followed
  by successful compiled interface, trait self, request autoload, diagnostic
  exception and completion callback signature checks.
- The separate MCP suite passes 74 tests / 525 assertions, with 6 skips, using
  a container child subreaper. Initial combined runs failed timeout/process
  cleanup in the minimal sleep-PID1 environment; `ps` and a subreaper fixed the
  test environment, without MCP source changes. Failed logs remain preserved.

All native work was serial inside the independent container. Final peak was
1,990,537,216 bytes, with zero OOM events. A detected swap-limit drift stopped
one attempt before compilation; limits were restored and checked throughout
subsequent tasks. Interrupted/preflight-failed attempts are not counted as passes.

The CI repair was pushed before this optimization: PHPX `863a57f` was missing
remotely, and Compiler `22debe5d` corrected shorthand-ternary binding elimination
and stale codegen/SDK assertions. Its [Linux x64](https://github.com/swoole/typephp/actions/runs/46403646494),
[Linux arm64](https://github.com/swoole/typephp/actions/runs/46403646522),
[macOS arm64](https://github.com/swoole/typephp/actions/runs/46403646631),
[Windows x64](https://github.com/swoole/typephp/actions/runs/46403646605) and
[CodeQL](https://github.com/swoole/typephp/actions/runs/46403646804) workflows all
passed. These CI results apply to the repair commit; performance changes remain
uncommitted in both repositories and have the local validation above.

Reproduce with a baseline executable/library pair and candidate pair, built
under the same resource protections and SDK configuration:

```sh
TYPEPHP_BENCH_CPU=2 bash measure-optimized.sh /path/to/before /path/to/before-phpx/lib /path/to/after /path/to/after-phpx/lib /opt/php-8.5-nts/bin/php > /tmp/optimized-samples.tsv
```

Generated C++ excerpts: [optimized-generated-paths.txt](optimized-generated-paths.txt).
Final raw data: [optimized-samples.tsv](optimized-samples.tsv).
Full medians, hashes and scope: `optimized-results-x86_64.json` (local report).
Do not combine these production measurements with the earlier prototype batch.
