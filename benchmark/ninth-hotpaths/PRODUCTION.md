# Production ord/chr optimization

2026-12-04. Baseline Compiler `12b5871c`, PHPX `48a421a`; after is the working
implementation of String::byteAt and chrChecked. The earlier [ord](README.md)
and [chr](CHR.md) reports describe feasibility prototypes, not these results.

## Implementation

Compiler resolves builtin calls before specializing them. For native String
locals and parameters, ord consuming a dimension read may request an integer
byte from the ordinary dimension reader. The reader verifies the actual
receiver/index storage, preserves member-call evaluation order and captures
the integer at the old read point. Postfix integer indices are evaluated once.
Mixed/array/property/global/static/reference receivers, boxed integer mode,
dynamic indices and unsupported named/unpacked forms retain their reader.
No rule depends on a loop, function name, mask or input length.

PHPX String::byteAt lives in src/core/string.cc. It normalizes negative indices
without overflowing on PHP_INT_MIN and returns an unsigned byte in 0..255.
Invalid indices produce the string-offset warning, then the empty-string ord
behavior, unless the first diagnostic throws. No character String or generic
function call is needed on the valid path.

Known-integer chr keeps its inline cached-character path. Mixed chr uses the
PHPX chrChecked implementation in src/std/string.cc. It validates the integer
type natively and calls php::fn::chr; other types produce a native TypeError
with Zend's strict-mode message. No dynamic function dispatch or function
resolution is involved. Compiler uses the existing by-value call-argument lowering,
including references and temporary property receivers.

PHP 8.5's cold chr out-of-range and ord non-single-byte paths now emit their
deprecations and bridge handler exceptions. Their bodies are in .cc files.
The ord result is captured before a diagnostic can replace its source. PHP
8.4 keeps its existing byte truncation and empty/multi-byte return values.

## Validation

- 12 Compiler/optimizer unit tests, 111 assertions, pass.
- PHPX byte API tests: GCC and Clang against PHP 8.5 NTS, and GCC against
  PHP 8.4 ZTS: five tests pass in each configuration. All 256 bytes, positive
  and negative offsets, extreme integers, cached storage, type errors,
  diagnostic exceptions and reentrant replacement are covered.
- PHPX full std_string plus byte API suite: 37 tests pass.
- Final PHP 8.5 targeted PHPT batch: 7/7 pass. Final PHP 8.4 batch, using a
  separate conversion directory and --php-version 8.4: 4/4 pass.
- All three new PHPT bodies also match native Zend output directly.
- Clang -O0 self-bootstrap builds all 197 translation units; signature checks
  pass. The resulting native tpc passes all three new byte PHPTs.
- The initial expanded batch passed 82/83 on PHP 8.5: bindec_edge omitted
  invalid-input deprecations from its expected output. The subsequent fix
  explicitly checks diagnostic levels/messages and bridges handler exceptions
  in PHPX's four base-conversion wrappers, including base_convert's infinite
  result ValueError. The expanded stdlib/lifetime suite now passes **84/84 on
  both PHP 8.5 NTS and PHP 8.4 ZTS**; GCC/Clang math native suites pass 28 tests
  each on both versions. These follow-up changes are separate from the byte
  optimization measurements below. The initial PHP 8.4 attempt also reused
  incompatible conversion state from 8.5; final runs use isolated directories.
  Earlier failed logs remain preserved.

Windows/macOS and PHP 8.5 ZTS CI have not been run for this working tree.

## Measurement method

Normal Compiler builds, GCC 11.4 -O2, matching Release/NTS PHP 8.5.1 and Release
PHPX; no LTO and no generated-C++ substitutions or prototype DSOs. Zend OPcache
is enabled and JIT disabled. The existing independent container has a 4 GiB
hard limit, no additional swap, and a four-CPU quota. Native builds and timed
processes are serial; timing uses CPU 4 affinity.

Each process warms 65,536 iterations/bytes, then measures 4,194,304. Process CPU
time excludes startup. Frame CRC32 reads the complete output and is included
for all engines. chr kernels generate and read back a byte; mixed also includes
array lookup. These are kernel measurements, not application speedup claims.

Ten rounds rotate before/after/Zend; two batches are reported separately,
without pooling medians or discarding samples. Every timed checksum is checked
against an independent Python byte-sum/CRC32 oracle. Separately, 1023 ord and
531 chr semantic observations match their Python/Zend oracles, and all eight
chr out-of-range deprecations in the explicit probe now match Zend.

The four executables' loader traces verify that before loads the old SDK and
after loads the new SDK. A shared PHPX directory must not override their RPATH
through LD_LIBRARY_PATH. The fixed measurement script and PHP drivers are copied
to an external snapshot before execution. Earlier shared-library-path samples
and an interrupted script run are preserved separately and are not results.

## Final paired results

Batch A: all 420 keys and checksums valid.
| Case | Frame bytes | Before ms | After ms | Zend ms | Saved | Before/Zend | After/Zend |
|---|---:|---:|---:|---:|---:|---:|---:|
| byte_ord | 256 | 210.702 | 34.933 | 118.814 | 83.42% | +77.34% | -70.60% |
| byte_pair | 256 | 409.270 | 51.531 | 211.034 | 87.41% | +93.94% | -75.58% |
| byte_equal | 256 | 103.574 | 99.284 | 134.784 | 4.14% | -23.16% | -26.34% |
| chr_int | 256 | 76.733 | 78.541 | 136.300 | -2.36% | -43.70% | -42.38% |
| chr_mixed | 256 | 256.529 | 131.596 | 163.642 | 48.70% | +56.76% | -19.58% |
| encode | 32 | 93.106 | 89.247 | 130.750 | 4.15% | -28.79% | -31.74% |
| encode | 256 | 88.634 | 87.696 | 117.969 | 1.06% | -24.87% | -25.66% |
| encode | 4096 | 87.270 | 82.649 | 113.145 | 5.30% | -22.87% | -26.95% |
| append | 32 | 95.608 | 90.642 | 85.249 | 5.19% | +12.15% | +6.33% |
| append | 256 | 82.398 | 77.963 | 81.691 | 5.38% | +0.87% | -4.56% |
| append | 4096 | 80.508 | 75.059 | 73.282 | 6.77% | +9.86% | +2.42% |
| xor | 32 | 277.006 | 107.312 | 176.596 | 61.26% | +56.86% | -39.23% |
| xor | 256 | 272.956 | 99.400 | 170.391 | 63.58% | +60.19% | -41.66% |
| xor | 4096 | 264.168 | 97.482 | 158.948 | 63.10% | +66.20% | -38.67% |

Batch B: all 420 keys and checksums valid.
| Case | Frame bytes | Before ms | After ms | Zend ms | Saved | Before/Zend | After/Zend |
|---|---:|---:|---:|---:|---:|---:|---:|
| byte_ord | 256 | 217.220 | 31.936 | 120.504 | 85.30% | +80.26% | -73.50% |
| byte_pair | 256 | 385.878 | 57.002 | 195.422 | 85.23% | +97.46% | -70.83% |
| byte_equal | 256 | 101.276 | 99.746 | 135.091 | 1.51% | -25.03% | -26.16% |
| chr_int | 256 | 74.489 | 80.639 | 137.639 | -8.26% | -45.88% | -41.41% |
| chr_mixed | 256 | 285.173 | 139.273 | 180.701 | 51.16% | +57.81% | -22.93% |
| encode | 32 | 97.584 | 95.908 | 134.405 | 1.72% | -27.40% | -28.64% |
| encode | 256 | 93.084 | 94.531 | 124.142 | -1.56% | -25.02% | -23.85% |
| encode | 4096 | 86.917 | 88.249 | 126.000 | -1.53% | -31.02% | -29.96% |
| append | 32 | 95.399 | 89.616 | 85.427 | 6.06% | +11.67% | +4.90% |
| append | 256 | 84.429 | 77.813 | 76.001 | 7.84% | +11.09% | +2.38% |
| append | 4096 | 81.392 | 74.020 | 72.906 | 9.06% | +11.64% | +1.53% |
| xor | 32 | 284.951 | 107.841 | 171.801 | 62.15% | +65.86% | -37.23% |
| xor | 256 | 281.113 | 99.479 | 162.517 | 64.61% | +72.97% | -38.79% |
| xor | 4096 | 272.392 | 96.090 | 157.072 | 64.72% | +73.42% | -38.82% |


The final two batches contain **840 valid samples**, with no discarded rounds.
Time saved is `1 - after/before`; gaps are `TypePHP/Zend - 1`. Negative gaps
mean TypePHP uses less CPU time. Ranges below span the separate batch medians
(and the three frame lengths for XOR); they are not confidence intervals.

- Single-byte ord: **83.42%–85.30% less time**, 70.60%–73.50% below Zend.
- Two-byte assembly: **85.23%–87.41% less time**, 70.83%–75.58% below Zend.
- Mixed chr: **48.70%–51.16% less time**, 19.58%–22.93% below Zend.
- XOR packet encoding: **61.26%–64.72% less time**, 37.23%–41.66% below Zend.

Known-integer chr round-trip time increases **2.36%–8.26%**, remaining
41.41%–42.38% below Zend. Its native implementation now also includes the PHP
8.5 diagnostic range guard. This regression is recorded rather than counted
as a benefit; it remains below the current 30% priority threshold. Untargeted
append controls and other small differences are retained in the tables;
whole-program layout, SDK layout and shared-host variation limit attribution
of those changes. No direct byte-append optimization was introduced.

Peak container memory across builds and validation was **2,226,925,568 bytes**;
all recorded OOM and OOM-kill counters remain zero.


## Reproduction

Build each revision's two projects with --job 1 in the authorized serial
container, using that revision's matching SDK. Preserve the old binaries and
SDK while building the new version:

```sh
php -n bin/tpc.php benchmark/ninth-hotpaths/project.yml --job 1 -O2 --no-progress \
  --output WORK/after/ninth-hotpaths --build-dir WORK/after-build
php -n bin/tpc.php benchmark/ninth-hotpaths/chr-project.yml --job 1 -O2 --no-progress \
  --output WORK/after/chr-protocol --build-dir WORK/after-chr-build
# LD_LIBRARY_PATH may contain PHP/system dependencies, but no shared PHPX path.
# Verify all four binaries load the intended SDK (Linux: LD_TRACE_LOADED_OBJECTS=1).
TYPEPHP_BENCH_CPU=4 bash benchmark/ninth-hotpaths/measure-production.sh \
  BEFORE/ninth-hotpaths WORK/after/ninth-hotpaths \
  BEFORE/chr-protocol WORK/after/chr-protocol /opt/php-8.5-nts/bin/php > WORK/final-a.tsv
# Repeat as final-b.tsv. Save both after binaries' semantics output as
# after-ord-semantics.json and after-chr-semantics.json, and the chr diagnostics
# output as after-chr-diagnostics.txt.
python3 benchmark/ninth-hotpaths/summarize-production.py WORK
```

All raw results, loader traces, hashes, generated C++, binaries, build/test
logs and failed attempts remain outside Git at
`/tmp/typephp-hotpaths-20261130/byte-opt-20261204/`.
