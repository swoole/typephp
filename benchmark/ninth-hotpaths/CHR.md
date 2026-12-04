# chr and protocol byte processing

2026-12-04. Compiler `12b5871c`, PHPX `48a421a`. This extends the
[ord/string-offset audit](README.md). This is the initial feasibility audit;
the subsequent working implementation and final measurements are in the
[production report](PRODUCTION.md).
IoT protocol encoding and decoding are important workloads in their own right;
the games sampled by the earlier audit do not establish their usage frequency.

## Findings and priority

Known-integer `chr()` already lowers to inline `php::fn::chr(Int)`. That helper
returns Zend's cached `zend_one_char_string[byte]`, wrapped in `php::String`;
it does not allocate a new one-byte string. Returning a PHP string still needs
string value semantics. Replacing it with a C++ character would change the ABI.

The generated packet encoder already uses in-place append:

```cpp
packet.append(php::fn::chr((i + seed) & 255));
```

The benchmark's typed wrapper does still generate a default String, assignment
and return temporary; its assembly calls Variant assignment/destruction. This
is a possible general return-value optimization, rather than evidence that the
cached-character helper itself needs another implementation.

The two demonstrated opportunities are:

1. Fuse builtin `ord($payload[$i])` on native String/integer storage. In the
   XOR encoder the current read becomes a Variant and generic Zend `ord` call.
   The prototype replaces that read at its original statement with `byteAt()`;
   the XOR, native `chr()`, append, frame construction and CRC remain unchanged.
2. Consider an exact-integer fast path for builtin `chr()` with mixed input.
   The prototype helper accepts the existing Variant and resolved builtin
   function pointer. It returns the cached character only when the runtime
   zval is an integer in `[0,255]`; every other value executes the original
   generic call. This preserves strict parameter validation and PHP 8.5's
   out-of-range diagnostic. Known integer calls keep their existing ABI.

Both helpers live in a separate Release DSO in this experiment, without LTO.
The assembly retains exported helper calls. The script changes only the two
corresponding benchmark functions and reuses all other baseline link objects
and the exact same SDK library. Function names select audit substitutions;
production eligibility must depend on resolved builtins, types, storage and
evaluation order, never benchmark names, loops, masks or frame sizes.

Ordinary append controls are only 5.18%–10.63% slower than Zend. Known-int chr
and encode are already faster. Under the current 30% gap policy, defer further
append tuning and prioritize the two cases above. Direct byte append remains
an unmeasured possibility; no speedup for eliminating the chr String wrapper
at append sites has been established here.

## Measurement

GCC 11.4, program `-O2`, same Release/NTS PHP 8.5.1 and PHPX as the ord audit.
Zend OPcache enabled, JIT disabled. Existing dedicated container: 4 CPUs,
4 GiB, no additional swap, native jobs 1. Processes run serially on CPU 4.
Each process warms 65,536 bytes, then measures 4,194,304 bytes using process CPU
time; startup is excluded. Frames are 32, 256 and 4096 bytes. Encoding and XOR
read the full produced frame through CRC32, which is included in both timings.
The chr kernels generate a character and read it back through typed ord;
mixed also includes array lookup. These are kernel times, not isolated builtin
latencies or application throughput predictions.

Ten rounds rotate before/prototype/Zend. No sample is discarded. Two independent
batches have 330 samples each. Medians are reported separately below. Percent
gaps are `TypePHP/Zend - 1`; a negative gap means lower TypePHP elapsed time.
Time saved is `1 - prototype/before`. The known-int/append/encode controls do
not receive an optimization; their shifts, including 5.85%–6.09% for the chr
control, reflect whole-TU compilation/layout or measurement variation and
must not be attributed to a chr implementation improvement.

| Batch A case | Bytes/frame | Before ms | Prototype ms | Zend ms | Before/Zend | Prototype/Zend | Saved |
|---|---:|---:|---:|---:|---:|---:|---:|
| chr int round trip | — | 74.779 | 70.227 | 126.296 | -40.79% | -44.39% | 6.09% |
| chr mixed round trip | — | 262.067 | 145.160 | 161.962 | +61.81% | -10.37% | 44.61% |
| encode | 32 | 92.106 | 94.808 | 124.003 | -25.72% | -23.54% | -2.93% |
| encode | 256 | 88.949 | 89.410 | 114.935 | -22.61% | -22.21% | -0.52% |
| encode | 4096 | 87.203 | 86.005 | 111.674 | -21.91% | -22.99% | 1.37% |
| append control | 32 | 89.303 | 89.755 | 84.901 | +5.18% | +5.72% | -0.51% |
| append control | 256 | 82.752 | 83.189 | 74.802 | +10.63% | +11.21% | -0.53% |
| append control | 4096 | 78.248 | 79.046 | 71.062 | +10.11% | +11.23% | -1.02% |
| XOR encode | 32 | 271.401 | 103.382 | 170.308 | +59.36% | -39.30% | 61.91% |
| XOR encode | 256 | 267.793 | 99.945 | 161.950 | +65.36% | -38.29% | 62.68% |
| XOR encode | 4096 | 260.526 | 94.080 | 157.562 | +65.35% | -40.29% | 63.89% |

| Batch B case | Bytes/frame | Before ms | Prototype ms | Zend ms | Before/Zend | Prototype/Zend | Saved |
|---|---:|---:|---:|---:|---:|---:|---:|
| chr int round trip | — | 75.221 | 70.822 | 128.520 | -41.47% | -44.89% | 5.85% |
| chr mixed round trip | — | 258.789 | 147.035 | 166.286 | +55.63% | -11.58% | 43.18% |
| encode | 32 | 93.739 | 96.968 | 127.145 | -26.27% | -23.73% | -3.44% |
| encode | 256 | 90.380 | 91.321 | 118.554 | -23.76% | -22.97% | -1.04% |
| encode | 4096 | 88.622 | 87.928 | 115.297 | -23.14% | -23.74% | 0.78% |
| append control | 32 | 89.439 | 91.605 | 84.902 | +5.34% | +7.89% | -2.42% |
| append control | 256 | 83.275 | 83.412 | 75.889 | +9.73% | +9.91% | -0.16% |
| append control | 4096 | 77.925 | 78.900 | 71.223 | +9.41% | +10.78% | -1.25% |
| XOR encode | 32 | 275.072 | 106.511 | 179.007 | +53.67% | -40.50% | 61.28% |
| XOR encode | 256 | 276.681 | 97.894 | 161.992 | +70.80% | -39.57% | 64.62% |
| XOR encode | 4096 | 258.965 | 94.799 | 157.685 | +64.23% | -39.88% | 63.39% |

Across batches and sizes, mixed chr saves 43.18%–44.61%, finishing 10.37%–11.58%
below Zend. XOR saves 61.28%–64.62%, finishing 38.29%–40.50% below Zend. The
second improvement comes from ord fusion; chr is unchanged in that function.

## Correctness and remaining work

All three engines match an independent Python oracle for 531 observations:
every legal byte through both chr paths, seven strict TypeErrors, and complete
encoded/zero-filled/XOR payloads at four lengths. All 660 timed checksums also
match Python CRC32/byte-sum oracles, with every round/engine/case present once.
Peak container memory was 379,236,352 bytes; no OOM events occurred.

The explicit diagnostic probe confirms an **existing compatibility gap**:
PHP 8.5 deprecates chr outside `[0,255]` ([PHP manual](https://www.php.net/manual/en/function.chr.php)).
The current typed native helper silently truncates. Mixed baseline and prototype
each emit all four expected deprecations for `-1`, `256`, `PHP_INT_MIN` and
`PHP_INT_MAX`; the typed helper emits none. This audit does not fix that gap.
All timed inputs are legal bytes, so skipped diagnostics cannot explain the
reported performance. A production implementation should correct the typed
helper's cold diagnostic path and preserve error-handler exceptions.

Before shipping, apply the ord audit's receiver/index lifetime and ordering
requirements, validate references and shadowed/namespaced calls, and run
PHP 8.4/8.5, NTS/ZTS and Clang/MSVC regression coverage. The mixed experiment
requires its own references, exceptional handlers and wrong-type coverage.
The native prototype tests and measurements here are feasibility evidence;
they are not a completed production optimization or a full CI validation.

## Reproduction

Inside an authorized, capped serial container with the matching Release SDK:

```sh
php -n bin/tpc.php benchmark/ninth-hotpaths/chr-project.yml --job 1 -O2 --no-progress \
  --output WORK/before/chr-protocol --build-dir WORK/build > WORK/build.log 2>&1
python3 benchmark/ninth-hotpaths/build-chr-prototype.py WORK/build.log WORK/prototype
TYPEPHP_BENCH_CPU=4 bash benchmark/ninth-hotpaths/measure-chr.sh \
  WORK/before/chr-protocol WORK/prototype/chr-protocol /opt/php-8.5-nts/bin/php \
  > WORK/final-a.tsv
# Repeat as final-b.tsv. Collect semantics and diagnostics from both binaries
# and php -n benchmark/ninth-hotpaths/chr-run.php into ENGINE-{semantics.json,diagnostics.txt}.
python3 benchmark/ninth-hotpaths/summarize-chr.py WORK
```

The build log must contain the actual compile and link commands. Keep the same
PHPX library and original link objects available for prototype linking. Raw
JSON/TSV, failed/successful logs, generated C++, binaries, assembly, source
snapshots and hashes are external at
`/tmp/typephp-hotpaths-20261130/chr-audit-20261204/`; they are not repository data.
