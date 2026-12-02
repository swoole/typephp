# Frontend cache measurements

Generated JSON data is kept locally or as CI artifacts and is not tracked in
Git. The summaries below describe the recorded runs; their original reports
are retained in the local benchmark work directory.

The benchmark measures argument setup, preprocessing/incremental planning and
PHP-to-C++ conversion in a fresh PHP process. It stops before native object
compilation and linking. Initial opcode-helper preparation, when needed, belongs
to the cold sample; warm samples reuse its cached opcode outputs.

Run within the project's authorized resource-capped build environment:

```sh
php -n benchmark/frontend-cache/run.php project.yml \
  --output /tmp/frontend-cache/tpc --build-dir /tmp/frontend-cache/build \
  --job 1 -O0 --dry-run --no-progress --no-color
```

Use a fresh build directory for the cold sample. Repeat the same command in
separate processes for warm samples. Each process prints a `BENCHMARK_RESULT=`
JSON record containing phase times, regeneration count, snapshot size and peak
PHP allocation. Do not use `--force` for the warm-cache comparison.

## Recorded comparison

Both variants translate the same current compiler `project.yml`: 224 PHP inputs
and 188 generated C++/assembly sources. The baseline runs the three cache classes
from commit `dfa34723` through temporary Composer class-map overrides. `__DIR__`
in those temporary copies points to the original source location. The optimized
case uses the checkout's normal autoloader. Build directories are separate;
PHP, SDK, target name and command options match.

The environment is PHP 8.5.1 Release NTS on Linux x86_64, with a four-CPU quota,
4 GiB container memory, no extra swap, a private container lock and serial native
build jobs. The host is shared; filesystem page caches are not flushed.
Each case has one cold run, followed by three warm runs in alternating order
(`baseline/optimized`, `optimized/baseline`, `baseline/optimized`). All rounds
are retained in `results-x86_64.json` (local report).

| Warm sample, median of three | Baseline | Optimized |
| --- | ---: | ---: |
| Preprocessing and incremental planning | 10,369.206 ms | 1,785.107 ms |
| Conversion and generated metadata | 15,606.600 ms | 493.403 ms |
| Total frontend | 26,223.290 ms | 2,294.868 ms |
| Regenerated PHP inputs | 44 | 1 |
| Preprocessing snapshot | 105,828,074 bytes | 68,562,173 bytes |
| Peak PHP allocation | 741,588,992 bytes | 452,341,760 bytes |

Warm frontend elapsed time falls **91.25%** (11.43x speedup), and snapshot size
falls **35.21%**. The remaining regeneration is an existing anonymous-class
refresh in `AnonClassGenerator.php`; it is outside these two optimizations.

The single cold samples take 23,251.193 / 23,665.360 ms respectively: the optimized
sample is 1.78% slower. This comparison establishes a warm-build improvement;
it does not establish a cold-build speedup or an end-to-end C++ build speedup.

Output comparison checks 614 generated C++/declaration/arginfo files for all 224
inputs. 610 match byte for byte. Four C++ files differ only in six anonymous-opcode
lookup IDs derived from their separate build directories; mapping those IDs
produces identical contents. All six embedded anonymous PHP sources are byte
identical. The IDs are mapped by the corresponding anonymous source filename,
not removed with a wildcard normalization.

The implementation keeps preprocessing dependencies distinct from dependencies
discovered during conversion. Unchanged source/generator identities permit reuse;
dirty bodies discard those cached additions before resolving calls again. The
snapshot omits ordinary composed method bodies while retaining Trait templates,
Native method bodies, defaults, attributes and diagnostic locations. Cache schema
changes invalidate earlier snapshots and dependency records.
