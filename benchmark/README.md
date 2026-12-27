# TypePHP benchmarks

This directory contains repeatable performance workloads used to guide and
verify compiler/runtime optimizations. Benchmark results depend on the CPU,
PHP build, compiler, and system load, so compare PHP and TypePHP on the same
machine instead of committing absolute timing expectations.

Keep workload sources, runners, configuration and concise measurement summaries
in Git. Generated JSON results, source inventories and validation reports are
local artifacts excluded by `.gitignore`; preserve raw runs in an external work
directory or CI artifacts. Earlier recorded reports remain in Git history.
Composer/npm configuration and application/test JSON fixtures are independent
of this policy and remain versioned.

Source-frequency scanners accept an explicit manifest. Generate one for the
source trees being analyzed rather than depending on a previous local report:

```sh
php benchmark/create-source-manifest.php /tmp/typephp-sources.json compiler=src
php benchmark/third-hotpaths/scan.php /tmp/typephp-sources.json /tmp/third-usage.json
```

Pass additional `label=directory` or `label=file.php` arguments to include other
projects. Reusing a manifest fixes the input paths; scanners record current
content hashes so changes to those inputs remain visible.

- `bench.php` and `micro_bench.php` are the original general workloads moved
  from `examples/`.
- [gui-tree-shaking/](gui-tree-shaking/README.md) compares cold build time,
  generated C++ files and executable size with file-level tree shaking on and
  off, and checks the simulated GUI event stream against Zend PHP.
- `bridge/` measures calls, property operations, and container operations that
  cross the generated-code/PHPX/Zend boundary.
- `dynamic-call/` measures monomorphic and polymorphic runtime callables so
  call-site cache changes can be evaluated independently from direct AOT calls.
- `property-access/` builds and compares dynamic/static property access under
  Zend PHP and TypePHP.
- `static-cache/` measures static-array caches and late-static method dispatch.
- `hotpaths/` compares small literal membership, array-expression iteration,
  and native String/Array result storage against the compiler baseline and Zend PHP.
- `next-hotpaths/` audits computed min/max, repeated literal construction,
  typed property arithmetic and nested reads to select further optimizations.
- `third-hotpaths/` audits dynamic packed arrays, string concatenation and
  literal strict comparisons, retaining benchmark-only C++ prototypes.
- `fourth-hotpaths/` audits keyed scalar writes, single-level coalesce and
  presence checks, with frequency counts and benchmark-only prototypes.
- `fifth-hotpaths/` records mixed numeric operations and bool/float property-store
  optimizations, with source-frequency evidence, historical prototypes and paired
  before/after/Zend measurements.
- `sixth-hotpaths/` audits native math-call ABIs, prioritizing integer division
  and numeric rounding with source counts, C++/assembly inspection and prototype
  comparisons against Zend PHP.
- `seventh-hotpaths/` audits native scalar returns and array-property counts,
  retaining min/max prototypes, rejected scalar-property-read candidates and
  explicit Zend dispatch edge-case comparisons.
- `eighth-hotpaths/` audits empty-array initialization and packed array fill,
  with filename-filtered source counts, identical-binary factory comparisons,
  and rejected substring/hex prototypes.
- `array-capacity/` measures append-count predictions for simple array builders,
  including resize counts, conservative eligibility and before/after/Zend data.
- [array-hotpaths/](array-hotpaths/README.md) compares indexed rows, counters,
  boundary keys and string lengths with Zend PHP and checks a 1.30x time limit.
- [row-batches/](row-batches/README.md) checks the same limit for 24 foreach
  loops covering row arithmetic, grouping, indexing and string processing.
- [string-batches/](string-batches/README.md) compares 48 string loops,
  including delimiter searches, byte offsets and prefix checks.
- [row-functions/](row-functions/README.md) measures 24 loops applying
  array functions, strict membership tests and numeric bounds to each row.
- [object-rows/](object-rows/README.md) measures 24 loops with property
  arithmetic, conditional reads, nested fields and method calls.
- [row-predicates/](row-predicates/README.md) checks 24 conditions used to
  filter rows, including strict membership, comparisons and fallback values.
- [numeric-batches/](numeric-batches/README.md) compares 24 numeric loops
  covering arithmetic, bitwise operations, shifts and integer bounds.
- [float-batches/](float-batches/README.md) compares 24 floating point loops
  covering weighted sums, rounding, range checks and math functions.
- [text-fields/](text-fields/README.md) compares 24 loops that read string
  offsets, split fields and search for characters in array records.
- [array-fields/](array-fields/README.md) compares 24 loops that count,
  search and aggregate lists and maps stored in array records.
- [price-fields/](price-fields/README.md) compares 32 loops that combine
  floating point fields with quantities, discounts, rounding and limits.
- [optional-strings/](optional-strings/README.md) compares 48 loops that
  read optional string fields before trimming, slicing, searching or splitting.
- [integer-fields/](integer-fields/README.md) compares 48 loops that
  use arithmetic, shifts, masks and integer functions on array records.
- [nested-fields/](nested-fields/README.md) compares 48 loops that
  read nested records for calculations, array operations and string tests.
- [column-fields/](column-fields/README.md) compares 48 loops that
  read numeric columns, individual bytes and paths with both integer and string keys.
- [string-chains/](string-chains/README.md) compares 48 loops that
  trim, slice or change case before measuring, matching or searching a field.
- [row-choices/](row-choices/README.md) compares 48 loops that select
  values from array rows, combine them with arithmetic or test computed totals.
- [row-matches/](row-matches/README.md) compares 40 loops that use PHP
  `match` on array fields and mixed values, including arithmetic and filters.
- [row-switches/](row-switches/README.md) compares 32 `switch` loops over
  row fields and mixed values, including grouped labels and numeric strings.
- [row-lookups/](row-lookups/README.md) compares 40 table lookups using
  row fields and mixed keys in sums, arithmetic, presence tests and filters.
- [row-filters/](row-filters/README.md) compares 40 loop conditions using
  optional fields, scalar comparisons and strict membership in literal lists.

`opcode-workers/` records end-to-end opcode worker measurements and a reproducible
comparison with the previous per-file process model.

Run the property benchmark from the repository root:

```bash
php benchmark/property-access/run.php
```

The property benchmark builds the generated application with `-O3` and LTO.
For meaningful results, link it against a Release build of PHPX as well; a
Debug/`-O0` `libphpx` makes property helper calls several times slower and is
not representative of a release package.
