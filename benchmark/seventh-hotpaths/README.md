# Scalar result and property-count audit

Production Compiler/PHPX remain at `d4d48cd9` / `a8e4383` during this audit.
Only generated benchmark C++ is substituted. The recommended order is:

1. **Preserve proven native results through scalar returns**, starting with
   two-integer `min/max`. This removes boxing that remains after native selection.
2. **Fuse one-argument `count()` with a proven array-property read**. Keep recursive
   counts, mixed properties, arbitrary receivers and hooks on their current paths.
3. Float-only `min/max` is a secondary candidate: large per-call benefit but fewer
   explicit syntax candidates and a real Zend dispatch edge-case decision.

Do not prioritize the bool/float property-read specializations tested here.
The earlier deferred foreach, array-chain, membership, ordinary integer-array-read
and integer-property-store work remains outside this audit.

## Frequency and actual lowering

The fresh input manifest contains **536 application files** (shop 4, PAL 78,
RA2 454) and 224 compiler files. All 760 parse. These are lexical counts, not
runtime profiles or proof of actual C++ ABI/builtin resolution. The narrow
parameter/literal/cast subsets do not infer all local variables, inherited fields
or compound expressions.

| Application pattern | Sites | In loops |
| --- | ---: | ---: |
| All min calls | 254 | 80 |
| All max calls | 348 | 123 |
| Two explicit integer syntax operands, min | 31 | 4 |
| Two explicit integer syntax operands, max | 49 | 16 |
| Two explicit float syntax operands, min | 19 | 1 |
| Two explicit float syntax operands, max | 17 | 2 |
| count of a locally declared mutable this-array field | 143 | 27 |
| Locally declared mutable this-bool reads | 285 | 40 |
| Locally declared mutable this-float reads | 316 | 29 |

The declared-field subset excludes Native/readonly classes and readonly/static/
hooked/nullable fields. It excludes simple assignment/reference/compound targets
but is still a syntax subset, not a complete usage or eligibility count.
The 602 total min/max calls must not be presented as newly optimizable sites:
integer selection already avoids Zend dispatch, and many other calls are mixed,
variadic or array forms. Float pairs have only 36 explicit syntax candidates,
three in loops; that does not establish broad application frequency.

Current generated integer return:

```cpp
php::Var result;
result = (left < right ? left : right);
if (UNEXPECTED(!result.isInt())) { /* strict return error */ }
return php::toInt(result);
```

`genIntegerMinMax()` already sets the exact lowered Int type. `parseReturn()`
chooses its strict scalar guard from the earlier PHP type inference instead of
that proven lowered ABI, creating a Variant and its destructor. The prototype
returns the existing native selection directly. Production work should consume
exact lowered storage after expression emission, preserving cleanup and retaining
strict checks for mixed, reference, overflow-capable and otherwise unproven values.
Do not globally remove return validation based on value-type inference.

Array-property count currently lowers as follows (the independent `$this` probe
confirms this exact path, rather than assuming the object-parameter example is
representative):

```cpp
php::Var value;
value = this_.attr(offset, php::AttrMode::Get);
auto result = php::fn::count(value);
value.unset();
return result;
```

The prototype reads a proven array slot and `zend_hash_num_elements()` once,
with no array COW copy or element traversal. It retains exact CE, standard read
handler and lazy-object checks, dereferences reference slots, and falls back to
the checked property read plus ordinary count. Helpers use GCC `noipa` so their
out-of-line PHPX ABI cost is retained. Public mutable fields are the measured
subset. A production implementation belongs in PHPX `.cc`, must receive the
proper lexical scope/declaration, and needs hook, visibility, inheritance,
reference, receiver/reentry and lazy-object coverage. Only normal one-argument
count is eligible; `COUNT_RECURSIVE` must not be reduced to an element count.

The float prototype removes cached Zend calls, argument Variants and boxed
results for **two actual native Float operands only**. It does not optimize
mixed integer/float pairs, arrays, variadic, unpacked or namespaced shadow calls.

## Measurements

PHP 8.5.1 Release NTS, Release PHPX, GCC 11.4 `-O2` C++17, no LTO. Zend OPcache
is verified enabled; JIT is disabled. One native compiler/link task at a time,
CPU quota four, affinity CPU 2, memory limit 4 GiB, swap disabled. The host is
shared. Every before/prototype pair shares the same generated source (apart
from the declared substitutions), other link objects and runtime library.

Two batches reuse the same binaries. Ten rounds rotate before/prototype/Zend
order; discard round zero and take nine process CPU medians. Each process warms
up 1,000 iterations before measuring one million. **All 600 process checksums
match.** Timings exclude startup but include the complete measured loop, so
native selection also exposes normal compiler optimization opportunities.

| Case | Before B ms | Prototype B ms | Zend B ms | Reduction A / B | Prototype B vs Zend |
| --- | ---: | ---: | ---: | ---: | ---: |
| Integer min return | 6.408 | 0.510 | 23.649 | 92.98% / 92.04% | -97.84% |
| Integer max return | 6.841 | 0.511 | 23.809 | 92.90% / 92.53% | -97.85% |
| Array-property count | 28.938 | 13.774 | 22.695 | 51.87% / 52.40% | -39.31% |
| Float min | 44.467 | 1.764 | 33.548 | 96.11% / 96.03% | -94.74% |
| Float max | 43.058 | 1.347 | 33.520 | 96.82% / 96.87% | -95.98% |
| Nested float clamp | 80.873 | 1.828 | 40.538 | 97.73% / 97.74% | -95.49% |
| Bool property read | 14.511 | 13.148 | 26.623 | -0.45% / 9.39% | -50.61% |
| Float property read | 12.202 | 13.078 | 27.895 | -12.72% / -7.18% | -53.12% |
| Local array count control | 5.049 | 4.881 | 13.774 | 0.96% / 3.33% | -64.56% |
| Scalar control | 0.302 | 0.300 | 14.284 | 0.00% / 0.66% | -97.90% |

Reduction is `(1 - prototype / before) * 100`. Versus Zend is
`(prototype / Zend - 1) * 100`; positive means TypePHP takes longer. All integer
min/max, array-property count and float min/max/clamp cases win 9/9 retained
pairs in both batches. Array-property count changes from **27.51% slower than
Zend** before to **39.31% faster** in batch B.

Bool property reads regress 0.45% in A and improve 9.39% in B. Float property
reads regress 12.72% / 7.18%. The guarded helper adds class-cache/name/CE work to
an already inexpensive offset read; ordinary `$this` float fields with defaults
can also already use a hoisted native `attrFloat()` reference. Neither candidate
meets the consistent/high-return criterion. Local array count already lowers to
`rows.count()` and is a control, not another count optimization opportunity.
Control changes are not attributed to new optimizations.

These are prototype CPU microbenchmarks, not delivered production speedups or
whole-application gains. Full wall samples, hashes, assembly and logs remain in
`/tmp/typephp-hotpaths-20261130/seventh-audit`, outside Git. Observed cgroup peak
was 473,706,496 bytes; OOM and OOM-kill counters remained zero.

## Semantic boundaries

The semantic fixture checks 12 property observations (including typed aliases
and unset behavior), 49 pairs of Float inputs and 25 integer boundary pairs.
Every prototype result equals the existing TypePHP baseline. Initialized and
reference property observations and integer pairs also equal Zend.

Two existing differences are recorded explicitly, not suppressed as test passes:

- Fixed TypePHP properties restore defaults/zero rather than retaining Zend's
  uninitialized state, including the external Zend-unset probe. Six observations
  therefore differ. This is covered by the current incompatible-features policy;
  the prototype preserves it. This test does not establish arbitrary uninitialized
  property fallback compatibility.
- All 49 Float pairs match ordinary Zend dispatch (forced through a function-name
  parameter). **14 pairs differ from Zend's direct frameless dispatch** on NaN or
  signed-zero selection. The current TypePHP baseline already calls the regular
  handler. For example, min(-0.0, +0.0) preserves the first sign in the regular
  handler but selects the second sign in the measured direct path; a right-side
  NaN is ignored by the regular handler and selected by the direct path.
  `fmin/fmax` is not a semantic substitute. Before production float min/max work,
  explicitly choose and test the dispatch contract; do not silently change the
  existing behavior or claim complete Zend edge-case parity.

The first semantic probe assumed PHP's unset behavior and exposed the documented
TypePHP reset policy. An initial include-placement script and a cached-log retry
also failed; failed logs remain in the external directory. The final comparison
asserts exact baseline preservation and separately records known Zend differences.

## Reproduction

Generate an external source manifest, then run `scan.php MANIFEST OUTPUT.json`.
Scanners never compile. Build-producing commands below must run serially in the
project's authorized capped container, with matching Release PHP/PHPX inputs:

```sh
php -n bin/tpc.php benchmark/seventh-hotpaths/project.yml --job 1 -O2 --no-progress --no-color --output WORK/before --build-dir WORK/build > WORK/build.log 2>&1
python3 benchmark/seventh-hotpaths/build-prototype.py WORK/build.log WORK/prototype
TYPEPHP_BENCH_CPU=2 bash benchmark/seventh-hotpaths/measure.sh WORK/before WORK/prototype/prototype /opt/php-8.5-nts/bin/php > WORK/samples-a.tsv
# Repeat into WORK/samples-b.tsv. Keep the freshly scanned usage.json in WORK.
python3 benchmark/seventh-hotpaths/summarize.py WORK
```

Use a cold/forced build log containing actual g++ commands. The benchmark layout
expects WORK alongside the staged `phpx85nts` SDK for metadata hashing. Prepare
and build the independent semantic fixture as follows:

```sh
python3 benchmark/seventh-hotpaths/prepare-semantics.py WORK/semantics
php -n bin/tpc.php WORK/semantics/project.yml --job 1 -O2 --no-progress --no-color --output WORK/semantics/before --build-dir WORK/semantics/build > WORK/semantics/build.log 2>&1
python3 benchmark/seventh-hotpaths/build-prototype.py WORK/semantics/build.log WORK/semantics/prototype
WORK/semantics/before > WORK/semantics/before.json
WORK/semantics/prototype/prototype > WORK/semantics/prototype.json
php -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 WORK/semantics/run.php > WORK/semantics/zend.json
php -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 WORK/semantics/run-regular.php > WORK/semantics/zend-regular.json
python3 benchmark/seventh-hotpaths/compare-semantics.py WORK/semantics
```
