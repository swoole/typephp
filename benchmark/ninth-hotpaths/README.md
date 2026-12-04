# String-offset byte consumption audit

2026-12-04. Compiler baseline `12b5871c`, PHPX `48a421a`.
This initial audit recommended **fusing builtin `ord($string[$index])` for proven
native String storage**. The completed working implementation and its separate
measurements are in the [production report](PRODUCTION.md). The C++ substitutions
and helper DSO below are historical feasibility experiments.

The subsequent [chr and protocol audit](CHR.md) measures integer/mixed chr,
packet append and XOR encoding at several frame sizes. It also records the
existing PHP 8.5 out-of-range chr diagnostic gap.

## Frequency and filtering

The fresh manifest snapshots 761 files: 225 compiler files and 536 application
files (shop 4, PAL 78, RA2 454). All parse and their SHA-256 values are verified.
Counts are lexical sites, not measured execution frequency or ABI eligibility.

| Application syntax | Sites | Lexically inside loops |
|---|---:|---:|
| `ord()` | 35 | 28 |
| `ord()` consuming a dimension read | 31 | 24 |
| Same syntax with an explicitly typed non-reference String parameter receiver | 17 | 13 |
| Dimension reads from explicitly typed, non-reference String parameters | 27 | 20 |
| Runtime packed literals | 989 | 329 |
| Strict nonliteral comparisons | 1260 | 493 |
| Plain variable/dimension/property conditions | 1468 | 419 |

The dimension rows overlap; do not add them or treat every dimension as a
proven string read. The ord counts remain 35/28 and 31/24 after excluding
filenames ending in Check/Probe/Test. Real uses include per-byte INI CRC and
INI whitespace/number scanning, CSF two-byte decoding, tile data and pixel
processing. These are useful byte-processing operations even though their
number of source sites is smaller than the number of array operations. No
whole-application profile or application-wide speedup is claimed.

The initial packed-return screen revealed a different path: a standalone
`return [$a, $b]` can lower through an internal tuple and then a PHP Array
wrapper. That wrapper remains expensive, but the application sample contains
**zero** functions matching the compiler's narrow tuple-return source shape.
It is not promoted on the strength of that microbenchmark. Ordinary local
packed construction was measured separately and remains below the 30% priority
threshold. This distinction prevents treating the tuple benchmark as evidence
that all 989 packed sites have its gap.

A final four-round screen reuses the retained baseline executable, with all
96 checksums verified. It supplies these reasons to defer other candidates:

| Case | Baseline / Zend − 1 | Decision |
|---|---:|---|
| Two mixed integer packed elements | -12.04% | Already faster |
| Two mixed String packed elements | +14.19% | Below threshold |
| Four mixed String / array elements | +12.91% / +15.87% | Below threshold |
| Strict false / mixed-integer comparison | -16.08% / -38.34% | Already faster |
| Mixed condition | -2.13% | No qualifying gap |
| Native Float floor / ceil | -87.64% / -87.81% | Already faster |
| Indexed character literal equality | -26.45% | Already faster |
| String-valued array element | +12.38% | Below threshold |

## Generated code and proposed general rule

The native String receiver already calls `String::offsetGet()`, which returns
a String. Its result is nevertheless captured as a Variant, and builtin
resolution then falls back to the generic Zend call:

```cpp
php::Var temporary;
temporary = bytes.offsetGet(offset);
result = php::toInt(php::call(ord_function, php::VarList{temporary}));
temporary.unset();
```

The `storage` prototype retains String storage and calls the existing native
`php::fn::ord(temporary)`. The `fused` prototype reads a native integer at the
original fetch statement and eliminates both the single-character value and
the ord call:

```cpp
byte = typephp_audit::byteAt(bytes, offset);
result = byte;
```

The helper normalizes negative offsets using the existing String rules and
reads `static_cast<unsigned char>(bytes.data()[position])`. It returns a byte
value in 0..255, including NUL and bytes above 127. Invalid offsets use the
original SDK `offsetGet()` path. Current `offsetGet()` already reuses Zend's
single-character string cache; the measured improvement comes from eliminating
wrapping, conversions, cleanup and generic call dispatch.

Assembly confirms that the single-byte probe changes from offsetGet, Variant
assignment/destruction, function-cache resolution, `php::call()` and cleanup
to one exported `byteAt()` call. The two-byte probe retains two exported byte
calls and its original integer combination. The helper is a separate Release
DSO, with no LTO: its body is not inlined into the benchmark translation unit.

Production eligibility must use **actual lowered C++ String storage**, not
merely a narrowed PHP value type or an ordinary array's unknown element type.
Start with native integer indices and a resolved builtin `ord`, retaining
existing paths for unsupported index/receiver representations and shadowed or
dynamic calls. The optimization must not depend on a loop, function name,
index mask, input value or input size.

A PHPX `String::byteAt()` method is a suitable production API: it preserves
the receiver-before-index ordering of the existing C++ member call. Compiler
lowering must reuse the existing receiver/key evaluation and capture points,
evaluate the index once, and retain postfix effects and reentrant receiver
snapshots. The audit's integer capture stays at the old read statement; this
sequencing refinement produces a byte-identical executable to the measured
fused variant. Do not independently reparse/reorder the operands when shipping
the optimization. This adds no dynamic argument machinery.

## Final performance evidence

PHP 8.5.1 Release/NTS, Release PHPX, GCC 11.4, program `-O2`, no LTO, OPcache on
and JIT off. The dedicated container has four CPUs, a 4 GiB hard limit and no
extra swap; native builds remain serial. Runs pin to CPU 4 on a shared host.
Each process warms 65,536 iterations, then measures 4,194,304. Process startup
is excluded; fixture creation once per measured loop is included.

Ten rounds rotate before/storage/fused/Zend order. No round is discarded.
The final two batches contain **560 valid checksums**, including controls.
The variants reuse the baseline's other link objects and byte-identical PHPX
library. Only the two byte-consuming C++ functions change. Basenames/project
metadata match. The input source, generated C++, ELF hashes, disassembly and
all raw rounds remain outside Git.

Time reduction is `1 - prototype / before`; positive `/ Zend - 1` means slower.
The two-byte row is a little-endian byte-combination kernel, not a complete
CSF parser or an application benchmark. Percentages below describe each batch's
own medians; batches are not pooled and ranges are not confidence intervals.

| Batch/case | Before ms | String storage ms | Fused ms | Zend ms | Storage reduction | Fused reduction | Before / Zend − 1 | Fused / Zend − 1 |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| A / one byte | 208.977 | 94.500 | 30.612 | 126.959 | 54.78% | 85.35% | +64.60% | -75.89% |
| B / one byte | 216.277 | 89.079 | 30.845 | 118.522 | 58.81% | 85.74% | +82.48% | -73.98% |
| A / two bytes | 390.804 | 163.208 | 45.075 | 201.868 | 58.24% | 88.47% | +93.59% | -77.67% |
| B / two bytes | 384.397 | 164.058 | 44.451 | 210.554 | 57.32% | 88.44% | +82.56% | -78.89% |

Both fused targets win all 20 before/after pairs. Beyond the String-storage
variant, direct byte reading reduces time another 65.37–67.61% for one byte
and 72.38–72.91% for two bytes. The existing path exceeds the 30% Zend-gap
priority threshold in both batches.

Unmodified controls remain in both batches; these changes are not optimization
claims:

| Control | Fused time reduction A / B | Fused vs Zend A / B |
|---|---:|---:|
| Indexed character literal equality | +9.75% / -3.61% | -30.59% / -21.18% |
| String-valued array element | -1.11% / +0.71% | +10.31% / +8.61% |
| Strict mixed/integer comparison | +8.27% / +16.27% | -41.52% / -37.75% |
| Ordinary four-element String array | +16.04% / +2.62% | +3.21% / +14.69% |
| Scalar control | +50.12% / +49.04% | -96.97% / -96.68% |

Scalar control changes from 3.978/4.005 ms to 1.985/2.041 ms, despite unchanged
source. Whole-TU optimization/layout effects have not been isolated. Its large
relative change is retained, alongside its roughly 2 ms absolute difference;
the target reductions are 178–346 ms. Other controls also move. The repeated
target gains and removed calls support feasibility, but exact percentages need
a stable environment and fresh production measurements before shipping.

## Correctness and scope

All four native variants (including the dispatch-only intermediate) match
**1,023 complete Zend observations** covering every byte value, positive and
negative valid offsets, NUL/high bytes and two-byte combinations. An additional
native probe compares 523 original/fused reads, including empty strings,
out-of-range offsets and `PHP_INT_MIN/MAX`, and verifies ownership/source
contents. Invalid-offset diagnostics remain the original SDK contract; this
does not claim to repair pre-existing PHP compatibility differences.

Production validation remains necessary: error-handler/throw behavior, index
side effects and receiver replacement, property/temporary receivers, namespace
shadowing and aliases, index representation boundaries, both supported PHP
versions, Clang/MSVC and current compiler/PHPX CI. This audit does not report
those unperformed checks as passing. Native work stayed serial; peak cgroup
memory was 566,534,144 bytes with zero OOM/OOM-kill events.

## Reproduction

Create a source manifest with `../create-source-manifest.php`, or immutable
snapshots carrying both `source_sha256` and `original_paths`, then run:

```sh
php -n benchmark/ninth-hotpaths/scan.php /tmp/manifest.json /tmp/usage.json
```

With a matching Release SDK, build the baseline inside the authorized serial
container. Use a cold log containing the real compile/link commands:

```sh
php -n bin/tpc.php benchmark/ninth-hotpaths/project.yml --job 1 -O2 --no-progress \
  --output WORK/before/ninth-hotpaths --build-dir WORK/build > WORK/build.log 2>&1
python3 benchmark/ninth-hotpaths/build-prototype.py WORK/build.log WORK/storage storage
python3 benchmark/ninth-hotpaths/build-prototype.py WORK/build.log WORK/fused fused
TYPEPHP_BENCH_CPU=4 bash benchmark/ninth-hotpaths/measure.sh \
  WORK/before/ninth-hotpaths WORK/storage/ninth-hotpaths WORK/fused/ninth-hotpaths \
  /opt/php-8.5-nts/bin/php > WORK/final-a.tsv
# Repeat into final-b.tsv, and collect `semantics` output from each executable
# plus run.php; build the optional dispatch variant for its semantic comparison.
python3 benchmark/ninth-hotpaths/summarize.py WORK
```

`WORK` is an actual external directory, with PHP/SDK library dependencies
available through `LD_LIBRARY_PATH`. Raw JSON/TSV, source snapshots, generated
C++, binaries, PCH, DSOs and logs from this audit reside in
`/tmp/typephp-hotpaths-20261130/ninth-audit-20261204/`, outside the repository.
