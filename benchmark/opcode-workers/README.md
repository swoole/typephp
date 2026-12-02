# Embedded opcode worker measurements

Generated JSON data is kept locally or as CI artifacts and is not tracked in
Git. Historical summaries below describe the recorded runs; their original
reports can be retrieved from Git history.

The native opcode compiler accepts `--job N` and executes a binary task manifest
with up to N persistent processes. Each file gets its own PHP request; worker
caches are isolated and the parent publishes completed blobs atomically.

These are **opcode-stage wall times**, including result collection, durable-cache
publication and staging cleanup. Source discovery/cache resolution and building
the native helper are outside the timer. Each case uses a fresh OPcache directory;
the host filesystem page cache was not flushed. Both exploratory batches use the
same 384 input paths and produce 383 blobs plus one skipped SDK stub.

| Mode | Batch A | Batch B |
|---|---:|---:|
| One process per file | 5305.822 ms | 5891.725 ms |
| One reused worker | 254.352 ms | 273.106 ms |
| Three reused workers | 898.282 ms | 425.608 ms |

One-worker time falls 95.21% / 95.36% from the per-file baseline.
Warm one-worker batches take 12.382 / 14.434 ms and start no native helper.
The container has **one CPU quota**: three-worker numbers include scheduling and
startup costs and do not measure multicore scaling. Both batches and all costs
are retained, including the slower three-worker results.

Across all 2,965 vendor PHP files, both one and three workers produce 2,949 blobs,
skip the same 16 non-executable sources and have zero subsequent warm misses.
The runs take 2,362.637 / 2,495.937 ms respectively; no full-vendor legacy time was
measured. Exact validation counts, environment, source fingerprints and costs
are in `results-x86_64.json` (local report).

Run inside the project's authorized capped build environment, with a native
helper already built from this checkout for the same PHP SDK. The default is one worker; the final
argument explicitly chooses another worker count. By default, `inputs.php`
selects up to 384 evenly spaced paths from the sorted installed vendor PHP tree.
The selection is deterministic for that tree and is saved as `sample-files.json`
in the external output directory. No source inventory is required in Git.

The historical measurements used the earlier fixed `files.json` sample.
Pass that local manifest as the final argument to reproduce the same input set;
the default selector may produce different success/skip counts and timings.

```sh
php -n benchmark/opcode-workers/run.php /absolute/path/typephp-opcode-compiler /tmp/opcode-worker-measurements 1
# Optional fixed relative-to-checkout or absolute source paths:
php -n benchmark/opcode-workers/run.php /absolute/path/typephp-opcode-compiler /tmp/opcode-worker-fixed 1 /tmp/sample-files.json
```

The benchmark checks equal success/skip sets and proves warm-cache reuse without
starting the native helper. It uses the retained single-file diagnostic entry
point for the legacy comparison; production builds use the manifest interface.

## Four-CPU quota comparison

The user-authorized rerun changes only the container CPU quota to four
(`cpu.max=400000 100000`), retaining 4 GiB memory and no additional swap. Native
C/C++ build jobs remain one; opcode jobs are explicitly four. A PID probe proves
four worker processes each handle two isolated requests successfully.

Each dataset runs seven alternating rounds (`1/4`, then `4/1`); discard round zero
and use the median of six retained runs per worker count. Every case starts with
an empty opcode cache. Source filesystem pages are not flushed.

| Dataset | `--job 1` | `--job 4` | Less wall time | Speedup |
|---|---:|---:|---:|---:|
| 384 sampled files | 216.978 ms | 153.575 ms | 29.22% | 1.41x |
| 2,965 vendor files | 1435.160 ms | 778.518 ms | 45.75% | 1.84x |

Both worker counts produce identical success/skip sets: 383/1 on the sample,
2,949/16 on the full vendor. All warm reruns have zero misses. The full-vendor
four-worker cases still record quota throttling: the frontend/coordinator shares
the four-CPU budget with the workers. CPU time, throttling counters and all raw
rounds are preserved in `results-cpu4-x86_64.json` (local report).
These results demonstrate multicore benefit without implying linear scaling.
The earlier one-CPU data above remains a separate historical experiment.

Inside the matching capped Linux cgroup-v2 environment, with CPU quota four:

```sh
php -n benchmark/opcode-workers/measure-cpu4.php /absolute/path/typephp-opcode-compiler /tmp/opcode-worker-cpu4
# An optional third argument pins the sample for this runner too.
```
