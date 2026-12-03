# Runtime string-key array captures

This optimization applies to runtime PHP array literals whose keys are unique
string literals, such as `['id' => $id, 'name' => $name]`. It depends on key
syntax and value ownership; it does not depend on function names, loop shapes,
field names, input values or benchmark size.

A fresh scan of 534 application source files finds 843 distinct nonnumeric
string-key runtime array literals: PAL 212, RA2 623 and the shop example 8.
357 occur lexically inside loops. Another 243 occur in the compiler sample.
These are static candidate counts, not measured execution frequency or a claim
that every site takes this lowering. The source snapshots and their hashes are
kept outside Git; all 757 scanned files parse successfully.

## Implementation and semantics

The old lowering constructs a `std::pair<zend_string *, Variant>` for each
entry, copies its value into the HashTable and calls the out-of-line Variant
destructor for each pair. The new lowering uses a named array of PHPX
`StringKeyValueCapture` entries. Each entry uses the existing `ValueCapture`
storage and snapshots the value at its original capture point. PHPX consumes
these owned values when filling the new array, avoiding the second payload
reference increment/decrement pair. The insertion loop lives in `array.cc`;
the TypePHP-only declaration is included through `typephp_helper.h`.

Values retain their original order, reference behavior and COW ownership.
The forwarding constructor deliberately constructs a Variant before moving it
into capture storage: moving snapshots an indirect property/item prvalue
before the next value can mutate its receiver. Ordinary array assignment
continues to use `php::copyValue()` at its existing evaluation points.

Literal keys use local `const String &` bindings. Pool strings stay borrowed;
inline and Nano String temporaries stay alive through the factory call. Local
storage names skip existing PHP variables. Mixed/computed/duplicate keys,
unpack items and explicit by-reference items keep their existing lowering.
Cached literal templates keep their existing request-scoped path. PHPX still
uses Zend's normal string-key normalization, including numeric strings and
binary keys.

Named entry storage is also needed for exception cleanup. An isolated GCC
11.4/C++17 reproduction loses a previously constructed owner when a later
anonymous initializer-list element throws, while a named array releases it.
The generated code uses named storage, and both PHP and C++ exception tests
assert the preceding object's destruction. This is consistent with the class
of initializer-list cleanup problems described in the
[GCC PR 66139 patch history](https://gcc.gnu.org/pipermail/gcc-cvs/2020-April/278070.html);
the test result here is for the actual local toolchain.

## Measurement

Baseline: TypePHP `98b6ad03`, PHPX `cad0624`. Candidate: the same sources plus
this array lowering and owned insertion backend (PHPX commit `8c4cdcd`).
Baseline and candidate
executables have matching output basenames/project metadata and load their
own saved PHPX library. The archived compiler entry explicitly remaps the
TypePHP PSR-4 namespace and verifies its source path.

The environment is PHP 8.5.1 Release/NTS, GCC 11.4, program `-O2`, PHPX Release,
OPcache enabled and JIT off. Builds are serial inside the dedicated 4 GiB,
no-swap, four-CPU container. Runs rotate before/after/Zend order, pin to CPU 4,
warm the workload first, and use process CPU time. All rounds are retained.
`Time reduction = 1 - after / before`; positive `after / Zend - 1` means
TypePHP takes more CPU time. These microbenchmarks do not establish a
whole-application performance gain.

The primary workload reuses `../fourth-hotpaths/benchmark.php` with 4,194,304
iterations. The payload workload here uses 1,048,576 iterations and eight
fields populated from a mixed value. Its string is dynamically allocated, its
array is shared, and its object retains identity. Type/identity probes run
outside the timer; every timed result is checked against its expected checksum.

Two complete final-candidate batches are retained: 480 samples in total,
including controls. Each table uses the median CPU time of its own ten rounds.
All 480 checksums and payload identity/type probes pass. Executable and library
SHA-256 values remain unchanged throughout the second batch. Medians from the
two batches are **not pooled**: host conditions differ substantially, and
pooling can produce a ratio that is unrepresentative of either batch.

Batch A:

| Case | Before ms | After ms | Zend ms | Time reduction | After / Zend − 1 |
|---|---:|---:|---:|---:|---:|
| Three integer fields | 356.684 | 341.754 | 302.853 | 4.19% | +12.84% |
| Eight integer fields | 706.490 | 492.711 | 497.913 | 30.26% | -1.04% |
| Append 16 control | 565.039 | 645.592 | 864.139 | -14.26% | -25.29% |
| Fill 16 control | 265.284 | 262.171 | 295.487 | 1.17% | -11.28% |
| Eight mixed int fields | 170.881 | 132.118 | 121.877 | 22.68% | +8.40% |
| Eight mixed string fields | 214.549 | 137.363 | 123.808 | 35.98% | +10.95% |
| Eight mixed array fields | 208.292 | 150.297 | 127.492 | 27.84% | +17.89% |
| Eight mixed object fields | 206.493 | 151.716 | 148.591 | 26.53% | +2.10% |

Batch B, using exactly the same binaries and libraries:

| Case | Before ms | After ms | Zend ms | Time reduction | After / Zend − 1 |
|---|---:|---:|---:|---:|---:|
| Three integer fields | 356.382 | 318.697 | 299.030 | 10.57% | +6.58% |
| Eight integer fields | 735.898 | 546.670 | 515.654 | 25.71% | +6.01% |
| Append 16 control | 656.150 | 633.753 | 936.592 | 3.41% | -32.33% |
| Fill 16 control | 331.440 | 276.341 | 323.897 | 16.62% | -14.68% |
| Eight mixed int fields | 205.607 | 149.528 | 142.654 | 27.28% | +4.82% |
| Eight mixed string fields | 240.565 | 165.684 | 154.849 | 31.13% | +7.00% |
| Eight mixed array fields | 255.254 | 185.555 | 144.014 | 27.31% | +28.84% |
| Eight mixed object fields | 274.036 | 172.608 | 171.615 | 37.01% | +0.58% |

The high-priority evidence is the eight-field construction and mixed payloads:
their baseline gaps exceed 30% in both batches. Eight integer fields reduce
time by **25.71–30.26%**, mixed strings by **31.13–35.98%**, and mixed arrays
by **27.31–27.84%**. These are observed ranges across two batches, not
confidence intervals. Eight integer fields win all 20 before/after pairs;
each mixed int/string/array case wins 19/20 and the object case wins 20/20.
Three-field gains are smaller, and its final baseline gaps are below 30%; it
is a side benefit of the same generic backend, not a separate priority target.

Control results expose substantial noise/layout sensitivity: append changes
from -14.26% time reduction to +3.41%, and fill from +1.17% to +16.62%.
The append function's generated C++ is identical; its disassembly differs only
in link addresses, while its cache-line placement changes. These observations
do not establish the cause of every fluctuation. Control changes are retained
and are not attributed to this optimization. The target's eight-field and
refcounted-payload improvements repeat, but exact percentages need a more
stable machine before being treated as portable estimates.

The measured final Zend gaps are below 30% in both batches. Mixed arrays
remain **17.89–28.84%** slower and are close to the priority threshold; keep
this gap on record and recheck it before declaring it persistently below 30%.
No further tuning of already smaller gaps is included in this change.


## Validation

The final integration SDK includes PHPX `bfc1dd9` plus these array changes;
the performance SDKs both retain the matched `cad0624` baseline.

- PHP 8.5 full PHPUnit: 3,820 tests / 12,636 assertions, no failures; the
  existing 69 warnings, 40 deprecations and 14 skips remain.
- PHP 8.5 targeted PHPX native suites: 226 pass, one FFI-dependent skip.
  PHP 8.4 Debug/ZTS: 207 pass, the same FFI skip. Both include nine new array
  capture cases, testing ownership counts, all payload types, indirect
  prvalues, explicit references, key normalization, COW, duplicate updates,
  PHP/C++ exceptional cleanup and temporary String-key lifetime.
- PHP 8.5 affected PHPTs: 188 pass, one zip-dependent skip. PHP 8.4: all eight
  selected array/key-order/reference/cache PHPTs pass. PHP 8.4 code generation:
  17 tests / 72 assertions pass. The new PHPT checks 18 results, including
  property/source mutation order and reserved temporary-name collisions.
- Nano: 132 source units compile and link, dependency audit passes, and four
  output assertions match Zend, including 10,000 array constructions with
  inline binary String keys and array COW.
- Final-source `git diff --check` passes in both repositories. Validation
  remains serial in the dedicated 4 GiB container; recorded peak memory is
  2,384,519,168 bytes (2.22 GiB), with no OOM/OOM-kill events.

Raw measurements, source hashes, generated/disassembled functions, SDKs,
validation logs and rejected prototypes remain under
`/tmp/typephp-hotpaths-20261130/array-literal-capture-opt-20261203/`.


## Reproduction

Build the two primary executables from `../fourth-hotpaths/project.yml`, and
the two payload executables from this directory's `project.yml`, each with
its matching compiler and PHPX SDK, `--job 1 -O2`. Use separate build directories
and matching basenames. Supply any PHP dependency library paths in
`LD_LIBRARY_PATH`, then run:

```sh
TYPEPHP_BENCH_CPU=4 bash benchmark/array-literal-capture/measure.sh \
  /tmp/before/array-literal /tmp/before-sdk/lib \
  /tmp/after/array-literal /tmp/after-sdk/lib \
  /opt/php-8.5-nts/bin/php literal > /tmp/array-literal.tsv
TYPEPHP_BENCH_CPU=4 bash benchmark/array-literal-capture/measure.sh \
  /tmp/before/array-payload /tmp/before-sdk/lib \
  /tmp/after/array-payload /tmp/after-sdk/lib \
  /opt/php-8.5-nts/bin/php > /tmp/array-payload.tsv
```

Each command emits 120 rows: 10 rounds × 4 cases × 3 engines. Save raw rows,
SDK snapshots, generated C++, disassembly, object files, binaries and logs
outside the repository. Only reusable source fixtures and this report belong
in Git.
