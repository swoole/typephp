# Append capacity prediction

The compiler predicts nominal append counts for an empty local array immediately
followed by a simple builder loop. It changes the empty-value initializer only;
existing PHP writes, operand snapshots, loop conditions and callback ordering
remain in place. No per-insertion counter or runtime profiling is added.

Supported first-stage shapes:

- `for ($i = 0; $i < $size; ++$i) { $out[] = EXPR; }`, with one native integer
  variable or literal bound, a non-argument local counter and an explicitly
  non-mutating/non-calling value expression.
- A by-value `foreach ($input as $value)` or key/value variant, with one append,
  simple variable targets and fixed native Array source storage. The capacity
  comes from the source's O(1) element count, independently of sparse keys.
  Named function calls in the value are supported; other call shapes remain
  conservative.

Filters, multiple statements/writes, early exits, nested loops, reference
iteration, unknown iterables, globals/statics, boxed/reference bounds and
unsupported counter forms retain existing initialization. Output self-reads
and explicit mutations inside the appended expression also disable the hint.
Typed-array destinations and generators keep their existing paths.

`Array::withCapacityHint()` has a tiny inline guard: counts <=8 or >1,048,576
return the shared empty value. Actual table allocation is in PHPX
`Array::allocateWithCapacity()` in `src/core/array.cc`. Valid hints create a
sized, still-uninitialized HashTable header; bucket storage waits until the
first write. Capacity never creates elements or forces packed/mixed key layout.
RHS exceptions can still stop a loop early; a hint is not a semantic promise
that every predicted append will complete.

Large mixed-literal sizing was investigated and **not promoted**. Preliminary
source matches were class constants (`OriginalIniFloatPowers::ROWS` and the
compiler's universal-method registry), not established runtime hotspots. The
existing literal lowering is retained, consistent with prioritizing frequent
operations. The benchmark's mixed literal is therefore a control.

## Frequency

The preserved source manifest contains 760 files: 224 compiler and 536
application files. The final scan has no parse errors. It finds eight structural
compiler candidates (one for, seven foreach) and eight application candidates
(one for, seven foreach); five compiler and three application foreach sources
have non-reference array parameter syntax. The application for candidate has a
literal bound. Local native source inference can admit additional structural
matches. Excluding Check/Probe/Test filenames leaves these counts unchanged.

Examples include the game's 24-element path rebuilding, actor display-row
construction, party-role cells and array projection of movement speeds. These
are syntax sites, not call counts, C++ ABI proofs or measured application gains.
This intentionally conservative first stage does not cover every array builder.
Run `scan.php MANIFEST.json OUTPUT.json` to audit another source corpus; keep
manifests/results outside Git.

## Final measurements

PHP 8.5.1 Release NTS, OPcache on/JIT off, GCC 11.4 `-O2` with a Release SDK,
no LTO; four-core/4 GiB/no-swap container, native jobs=1, CPU affinity=2 on a
shared host. Ten rounds per batch rotate before/after/Zend ordering; discard
round zero and report process-CPU medians. Two batches reuse the binaries.

Each process warms approximately 2,097,152 scanned elements before timing.
Measured scans/appends are 16,777,216 for ordinary loop cases; literal control
constructs 12,582,912 values and filtered control retains half its scanned input.
The baseline uses the preserved compiler from before this change (production
sources corresponding to 0569a90a) and PHPX library 23ba027. The final SDK is
that base plus the capacity factory; unrelated concurrent PHPX work is excluded
from the staged SDK. No `withCapacityHint` call appears in the baseline's
generated benchmark source. All **600 sample checksums agree** across engines.

| Case | Before B ms | After B ms | Zend B ms | CPU time reduction A / B | After vs Zend B |
| --- | ---: | ---: | ---: | ---: | ---: |
| for 8 (control) | 208.690 | 203.434 | 334.573 | +4.59% / +2.52% | -39.20% |
| for 16 | 177.591 | 162.822 | 277.663 | +9.87% / +8.32% | -41.36% |
| for 64 | 151.812 | 125.412 | 240.239 | +18.89% / +17.39% | -47.80% |
| for 256 | 131.731 | 120.998 | 220.564 | +17.00% / +8.15% | -45.14% |
| for 4096 | 130.449 | 109.100 | 217.194 | +12.66% / +16.37% | -49.77% |
| for 65536 | 133.412 | 123.243 | 228.391 | +13.95% / +7.62% | -46.04% |
| foreach 64 | 552.792 | 478.331 | 284.068 | +12.44% / +13.47% | +68.39% |
| foreach 4096 | 526.918 | 466.681 | 249.206 | +8.79% / +11.43% | +87.27% |
| literal 12 (control) | 448.036 | 412.429 | 193.879 | +12.22% / +7.95% | +112.72% |
| filtered 256 (control) | 562.290 | 500.308 | 252.469 | +11.90% / +11.02% | +98.17% |

A negative Zend difference means less CPU time; a positive one means more.
The final generic foreach cases still take **68.39% / 87.27% more CPU time**
than Zend for 64 / 4096 elements. The unchanged literal control remains 112.72%
more expensive than Zend. This optimization does not close those broader gaps.

Unchanged lowering controls move materially: literal 12.22% / 7.95%, filtered
11.90% / 11.02% lower CPU time. The size-eight case allocates no predicted
capacity and moves 4.59% / 2.52%. Thus the table is a **whole-version comparison**;
not all speed differences can be attributed solely to eliminating resizes.
Binary layout, optimizer choices and the shared host affect results. No
whole-application speedup has been measured or claimed.

## Mechanism and rejected variants

Native tests instrument actual `nTableSize` changes: appending 1,024 values grows
the ordinary table **seven times** and the predicted table **zero times**.
Contents compare strictly equal; the predicted table stays packed and COW
mutation preserves a copy. Additional tests verify lazy data allocation,
ignored negative/small/oversized hints and mixed string/integer append keys.

Short samples were too noisy and are retained externally. The initial fully
inlined allocator produced a 4096-element for regression (2.68% / 7.55% more
CPU time). A fully out-of-line guard also cost small arrays. The final design
keeps only the cheap guard inline and allocation in the SDK source file.

A benchmark-only allocator shim separately runs the **same initial prototype
binary** while switching one validated allocation callsite between capacity 8,
capacity at most 1024 and full predicted capacity. It does not switch the range
input's bulk allocator. Return-site checks log exactly 4,608 hits for each
4096-element sample and 288 for each 65536-element sample; all checksums agree.
Across its two batches, full reservation versus capacity 8 reduces CPU time
2.46% / 15.48% (4096) and 3.04% / 3.21% (65536). The 1024 cap performs worse
than full reservation in both sizes/batches, so it was not selected. These
isolated measurements validate the allocation mechanism; they do not replace
the ordinary production version comparisons above. Probe source, assembly,
loader counts and intermediate variants are preserved outside Git.

## Validation

- PHPX array suites: 39/39 on PHP 8.5 Release NTS and 39/39 on PHP 8.4 Debug ZTS.
- Compiler PHPUnit: 3,818 tests, no failures, 12 skips; 69 existing warnings and
  40 deprecations. After removing mixed sizing, 22 focused tests pass again.
- Bootstrap: 197 translation units; signature regressions pass. Inspecting the
  bootstrap compiler's output confirms real capacity hints for variable/literal
  for bounds and native Array foreach sources.
- Array/loop PHPT: 87 pass. One unchanged legacy IteratorAggregate fixture
  emits startup return-type deprecations under this local PHP 8.5 NTS runtime;
  the same failure reproduces with the old compiler and old SDK library. Its six
  runtime assertions pass. Source and bootstrap runs both record the mismatch;
  it is not counted as a passing test. Annotation/INI experiments did not solve
  startup registration timing and were reverted; the fixture is unchanged.
- PHP 8.4: three targeted PHPTs pass, including capacity prediction, operand
  snapshots and the previously fixed scalar-offset CI case.
- Nano and Zend match all 26 semantic assertions, covering zero/small/large
  builders, negative bounds, sparse inputs, COW copies, reference aliases,
  repeated mixed row values and mapper callbacks mutating the original source.

All native builds and build-producing tests are serialized in the capped
container. Failed and intermediate logs remain outside Git; interrupted or
failed attempts are not counted as passing.

## Reproduction

Preserve a baseline compiler and SDK library before editing, build the benchmark
normally with each compiler using `--job 1 -O2` and separate external build
folders, and select the baseline library explicitly in a wrapper:

```sh
TYPEPHP_BENCH_CPU=2 TYPEPHP_BENCH_SCALE=16 bash benchmark/array-capacity/measure.sh WORK/before-run WORK/after /opt/php-8.5-nts/bin/php > WORK/samples-a.tsv
# Repeat into samples-b.tsv.
python3 benchmark/array-capacity/summarize.py WORK
php -n benchmark/array-capacity/scan.php MANIFEST.json WORK/usage-final.json
```

Raw JSON/TSV, source snapshots, binaries, generated C++, assembly and logs for
this run are in `/tmp/typephp-hotpaths-20261130/capacity-opt-20261202`, outside
Git. Only source, scripts and documentation belong in this directory.
