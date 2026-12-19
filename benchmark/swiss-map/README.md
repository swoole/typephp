# TypePHP Map benchmark

The default PHPX Map uses Swiss Tables. Compile with
`-D PHPX_USE_SWISS_MAP=0` to select `std::unordered_map`, or with
`-D PHPX_USE_SWISS_MAP=1` to select Swiss Tables explicitly. This is a
C++ preprocessor definition passed through tpc. Use the same setting for
all translation units and extensions sharing a map. Rebuild them together
after a switch because the layouts differ. Map iteration order is unspecified.

The TypePHP API stays the same. The private storage implements only the
operations used by PHPX. A Swiss rehash relocates slots. AOT reads copy
values, and active foreach guards reject structural changes.

For Zend object and `any` values the Swiss backend stores key-value pairs contiguously.
The control bytes still filter candidate keys. Each occupied hash slot holds
a 32-bit index into the entries. This adds one dependent read on lookup but
lets iteration and destruction walk a dense range. Erasing a key moves the
last entry into the vacated position. The other value types keep their
entries directly in the hash slots.

## Reproduce on Linux

Use PHP 8.5 NTS Release with OPcache, a matching PHPX Release SDK, Python 3
and GCC. Set PHP_HOME and PHPX_HOME and put php, php-config and the runtime
libraries on the appropriate paths. Run from this directory in the build
environment with the project's normal resource limits.

```sh
bash build.sh
python3 measure.py
```

The build script uses one compiler job and separate build directories for
each configuration. Both map backends compile identical PHP source with the
same compiler and SDK. No Abseil checkout or external library is needed.

## Object construction and indexing

[index.php](index.php) separates creation, conversion and table growth. It
measures creating a row, reading its field and releasing it (create), indexing
objects already stored in an array (existing), and constructing objects during
insertion with explicit reservation (new) or an automatic capacity hint (auto).
The last loop (local) builds an integer map using a key and value computed in
local variables. Index timings include destruction. The two construction loops
run consecutively, so the timing of deferred GC can affect their comparison.
For an isolated run use the following commands.

```sh
bash build.sh index-std index-swiss
python3 measure.py --group index
```

## Record workloads

[records.php](records.php) builds an index, looks up each ID once in a
permuted order and sums the values, then computes a second sum by scanning
the map. String queries are constructed separately from the inserted keys.
The workload covers three kinds of records.

- `object` maps string IDs to UserRecord objects using Zend classes.
- `native` maps sparse integers to NativeRecord objects. The Zend comparison
  uses a regular PHP class for this workload.
- `mixed` maps string IDs to alternating integers and numeric strings in
  `any` slots. Aggregation converts both to integers.

The same executable runs with automatic growth or explicit reservation of
the known number of distinct keys. The branch before the loop keeps the
compiler's automatic size prediction out of this comparison. The Zend PHP
version replaces each map with an array and drops reservation and Native
annotations. Build time includes object creation and insertion. Full time
includes function entry, build, lookup, scan, return and local cleanup.
Deferred GC may run later. Every sample checks counts and both sums.

## Scalar workloads

[driver.php](driver.php) generates distinct packed integers, sparse integers
and string IDs with a common prefix. All maps store integers. Queries visit
every key in a permuted order. [workload.php.in](workload.php.in) is expanded
for both key types. Zend and AOT arrays share the generated array.php.

- `grow` times insertions from an empty container through destruction.
- `import` starts with a PHP array. Each call constructs a typed Map or
  runs `array_replace([], $source)`, checks the count and two entries,
  then releases the result. Zend merges into a new PHP array. A Map
  validates each key and value and builds a new index. The source is
  prepared outside the timer. Both Map variants reserve its size.
- `hit`, `miss`, `increment`, `scan` and `churn` operate on an existing table.
  Churn erases and reinserts each visited key.
- `events` builds a frequency table over four passes with isset and an
  update or insert, sums squared counts, then drops the table.

The reserved variants call reserve before inserting into empty maps.
The cost is timed for grow and events. Without explicit reservation, the
compiler can use the input count for both loops. The event loop processes
the same input four times, so its forecast counts one pass. When keys come
from values or writes depend on a condition, the Swiss backend allocates
on the first insertion and grows in stages as distinct keys accumulate.
Explicit reservation still requests the full capacity. The Map import
here stays local. Returning the Map or passing it to another function
requires an owning Box and should be measured separately.

## Measurement

Set TYPEPHP_BENCH_CPU to a CPU available to the process or let the script
pick the first available one. Each configuration gets a warmup process
and twelve measured processes in rotating order. Process startup, input
generation and output are excluded. Reported times are medians in ns per
element, or per event for events. Percentages compare elapsed time, so
negative values indicate a faster run. The ignored artifacts directory
contains generated sources, binaries, index-runs.csv, index-summary.csv, records-runs.csv, records-summary.csv,
runs.csv and summary.csv. Round zero in each raw file is the warmup.
