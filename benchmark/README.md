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
- [row-searches/](row-searches/README.md) compares 40 string searches and
  comparisons using row fields, optional values and runtime search terms.
- [row-types/](row-types/README.md) compares 40 type checks on mixed lists,
  nested fields and optional values, including short-circuit conditions.
- [list-filters/](list-filters/README.md) compares 40 conditions that count
  mixed list entries using truth tests, strict comparisons and membership.
- [path-tests/](path-tests/README.md) compares 40 string conditions on
  lists and rows, including offsets, missing values and prefix checks.
- [split-tests/](split-tests/README.md) compares 40 conditions on tokens
  from `explode`, with strict comparisons, defaults and presence tests.
- [row-counters/](row-counters/README.md) compares 40 grouped counter
  updates with row keys, numeric strings, nested fields and default keys.
- [group-totals/](group-totals/README.md) compares 40 ways to build counts
  and totals from empty arrays using `??` and `??=`.
- [group-stats/](group-stats/README.md) compares 40 nested counter and
  sum updates using named and indexed fields in each group.
- [group-updates/](group-updates/README.md) compares 40 ways to update
  counts and totals in previously initialized groups.
- [string-maps/](string-maps/README.md) compares 40 loops that write
  trimmed, sliced or case-converted fields to lists and keyed arrays.
- [string-joins/](string-joins/README.md) compares 40 loops that concatenate
  row fields, identifiers and text into lists and keyed arrays.
- [row-formats/](row-formats/README.md) compares 40 loops that interpolate
  fields and format labels with literal `sprintf` patterns.
- [row-appends/](row-appends/README.md) compares 40 loops that append
  row fields, delimiters and transformed strings to a local buffer.
- [split-fields/](split-fields/README.md) compares 40 loops that extract
  one field from `explode` into a list or keyed array.
- [row-projections/](row-projections/README.md) compares 40 loops that build
  lists and records from direct, nested and optional fields.
- [column-projections/](column-projections/README.md) compares 40 loops that
  select and transform integer-indexed columns into lists and records.
- [row-destructuring/](row-destructuring/README.md) compares 40 `foreach`
  loops that unpack positional, named and nested rows for calculations and filters.
- [split-lists/](split-lists/README.md) compares 40 loops that assign
  `explode` results to local variables with positional destructuring.
- [table-searches/](table-searches/README.md) compares 40 membership,
  search and key checks against arrays built at runtime.
- [filter-callbacks/](filter-callbacks/README.md) compares 40 combinations
  of row predicates and consumers of `array_filter` results.
- [map-callbacks/](map-callbacks/README.md) compares 40 uses of
  `array_map` to project fields, transform strings and compute amounts.
- [reduce-callbacks/](reduce-callbacks/README.md) compares 40 reductions
  of rows with typed and untyped arrow functions.
- [query-callbacks/](query-callbacks/README.md) compares 40 early and
  full scans with the PHP 8.4 array query functions.
- [scalar-callbacks/](scalar-callbacks/README.md) covers 40 maps, filters
  and queries on integer and string lists.
- [captured-callbacks/](captured-callbacks/README.md) covers 40 filters
  and queries with captured thresholds and search strings.
- [sort-callbacks/](sort-callbacks/README.md) compares 40 uses of
  `usort` and `uasort` with single and compound comparisons.
- [map-strings/](map-strings/README.md) covers 40 combinations of
  trimming, case conversion, slicing and byte counts in `array_map`.
- [map-records/](map-records/README.md) compares 40 uses of `array_map`
  that return lists and records with transformed or reordered fields.
- [map-labels/](map-labels/README.md) compares 40 uses of concatenation
  and interpolation in `array_map` callbacks on lists and keyed rows.
- [map-captures/](map-captures/README.md) measures 40 `array_map`
  callbacks that use integer or string values from the enclosing function.
- [map-choices/](map-choices/README.md) measures 40 `array_map` callbacks
  that return conditional values, booleans or records with computed fields.
- [type-callbacks/](type-callbacks/README.md) measures 40 type checks
  in filters, maps and short-circuit queries on mixed values and records.
- [string-callbacks/](string-callbacks/README.md) measures 40 prefix,
  suffix and substring checks in filters, maps and short-circuit queries.
- [map-pairs/](map-pairs/README.md) compares 40 two-array maps that
  calculate amounts, join strings and build lists or keyed records.
- [keyed-filters/](keyed-filters/README.md) compares 48 filters that
  examine the key alone or combine it with a value or record field.
- [closure-callbacks/](closure-callbacks/README.md) compares 48 maps,
  filters, queries, reductions and sorts with single-return closures.
- [reduce-captures/](reduce-captures/README.md) measures 40 reductions
  with captured integers and strings in arrow functions and closures.
- [length-callbacks/](length-callbacks/README.md) measures 40 filters,
  maps, queries and reductions that compare string lengths.
- [count-callbacks/](count-callbacks/README.md) measures 40 uses of
  `count` and `sizeof` in filters, maps, queries and reductions against
  the newer baseline `fad5ae50`.
- [key-callbacks/](key-callbacks/README.md) measures 40 key existence
  checks in callbacks on rows, nested arrays and captured tables.
- [membership-callbacks/](membership-callbacks/README.md) measures 40
  strict and loose `in_array` checks on captured and nested lists.
- [chain-callbacks/](chain-callbacks/README.md) measures 40 callbacks
  that compare, search or measure trimmed, sliced and case-converted strings.
- [lookup-callbacks/](lookup-callbacks/README.md) measures 40 callbacks
  that use fields and iteration keys to look up values in captured arrays.
- [split-callbacks/](split-callbacks/README.md) measures 40 callbacks
  that test or extract individual fields from `explode` results.
- [split-size-callbacks/](split-size-callbacks/README.md) measures 40 callbacks
  that count split fields or compute the byte length of one field.
- [search-callbacks/](search-callbacks/README.md) measures 40 callbacks
  that test string search results and read literal, captured or row-specific needles.
- [string-metrics/](string-metrics/README.md) measures 40 callbacks
  that count substrings or compare strings and use the signed results.
- [replace-callbacks/](replace-callbacks/README.md) measures 40 callbacks
  that replace strings or compute the byte length after replacement.
- [join-callbacks/](join-callbacks/README.md) measures 40 callbacks
  that join lists of strings or integers and use the result or its byte length.
- [aggregate-callbacks/](aggregate-callbacks/README.md) measures 40 callbacks
  that compute sums, products, extrema and ranges of integer lists.
- [boundary-callbacks/](boundary-callbacks/README.md) measures 40 callbacks
  that read first and last keys or use them to fetch array elements.
- [slice-callbacks/](slice-callbacks/README.md) measures 40 callbacks
  that return slices, count their entries, read elements or reduce integers.
- [transform-callbacks/](transform-callbacks/README.md) measures 40 callbacks
  that extract keys or values, reverse arrays or consume these results.
- [merge-callbacks/](merge-callbacks/README.md) measures 40 callbacks
  that merge, replace or unpack two arrays, count entries or read a key.
- [key-set-callbacks/](key-set-callbacks/README.md) measures 40 callbacks
  that select or exclude keys, count the results or read one field.
- [row-array-pairs/](row-array-pairs/README.md) measures 40 foreach loops
  that combine two arrays, count the results or read one key.
- [row-array-views/](row-array-views/README.md) measures 40 foreach loops
  that copy, count or look up entries in slices, reversed arrays, keys and values.
- [row-boundaries/](row-boundaries/README.md) measures 40 foreach loops
  that read the first or last entry of an array or projection on PHP 8.5+.
- [endpoint-callbacks/](endpoint-callbacks/README.md) measures 40 PHP 8.5+
  callbacks that map, filter, query or sum first and last array values.
- [row-columns/](row-columns/README.md) measures 40 loops that project,
  count, sum and look up columns of nested records.
- [value-sets/](value-sets/README.md) measures 40 loops that build, count
  and query tables keyed by array values.
- [unique-rows/](unique-rows/README.md) measures 40 loops that remove
  duplicates, reindex the result, count entries and read individual keys.
- [value-filters/](value-filters/README.md) measures 40 loops that filter
  arrays by value with two-input array_diff and array_intersect calls.
- [assoc-filters/](assoc-filters/README.md) measures 40 loops that compare
  records by key and value with array_diff_assoc and array_intersect_assoc.
- [row-regex/](row-regex/README.md) measures 40 loops that test regular
  expressions and read captures from direct, nested and optional fields.
- [regex-callbacks/](regex-callbacks/README.md) measures 40 filters, maps
  and short-circuit array queries that call preg_match.
- [array-shapes/](array-shapes/README.md) measures 40 callbacks that
  chunk arrays, pad rows and combine keys with values.
- [row-shapes/](row-shapes/README.md) measures the same operations in
  40 foreach loops that retain arrays, count them or probe a single key.

`opcode-workers/` records end-to-end opcode worker measurements and a reproducible
comparison with the previous per-file process model.

The 38 reports from [row-searches](row-searches/README.md) through
[length-callbacks](length-callbacks/README.md) cover 1,536 cases. Each
compares the change at that stage with `095a7359` and Zend PHP 8.5.13
using 15 rounds. The sorting workload uses 4,096 batches of 64 entries
per case per round. Record and label mapping and single-return closures
use 8,192 such batches.
Maps with captures or conditions, callbacks with type, string or length checks,
keyed filters and reductions with captures use 15,625. Two-array maps
use 15,625 batches of 64 pairs. The other
workloads use two million input rows per case per round.
Short-circuiting queries can visit fewer rows. The reports include the
non-debug `-O2` build checks and reproduction commands.

All 689 cases above 1.30 times Zend's median in the baseline finished
within the limit. Across all 1,536 cases, 78 still took longer than Zend.
The highest ratio was 1.246 for [the integer key check](table-searches/README.md).
Against the earlier TypePHP binary, 101 medians increased. The largest
increase was [the exact length check](path-tests/README.md), from 12.39
to 16.56 ms, compared with 17.63 ms for Zend. These are per-case
measurements from successive runs on one host.

With `fad5ae50` as the baseline, the next 1,200 cases in
[count-callbacks](count-callbacks/README.md),
[key-callbacks](key-callbacks/README.md),
[membership-callbacks](membership-callbacks/README.md),
[chain-callbacks](chain-callbacks/README.md),
[lookup-callbacks](lookup-callbacks/README.md),
[split-callbacks](split-callbacks/README.md),
[split-size-callbacks](split-size-callbacks/README.md),
[search-callbacks](search-callbacks/README.md),
[string-metrics](string-metrics/README.md),
[replace-callbacks](replace-callbacks/README.md),
[join-callbacks](join-callbacks/README.md),
[aggregate-callbacks](aggregate-callbacks/README.md),
[boundary-callbacks](boundary-callbacks/README.md),
[slice-callbacks](slice-callbacks/README.md),
[transform-callbacks](transform-callbacks/README.md),
[merge-callbacks](merge-callbacks/README.md),
[key-set-callbacks](key-set-callbacks/README.md),
[row-array-pairs](row-array-pairs/README.md),
[row-array-views](row-array-views/README.md),
[row-boundaries](row-boundaries/README.md),
[endpoint-callbacks](endpoint-callbacks/README.md),
[row-columns](row-columns/README.md),
[value-sets](value-sets/README.md),
[unique-rows](unique-rows/README.md),
[value-filters](value-filters/README.md),
[assoc-filters](assoc-filters/README.md),
[row-regex](row-regex/README.md),
[regex-callbacks](regex-callbacks/README.md),
[array-shapes](array-shapes/README.md) and
[row-shapes](row-shapes/README.md) used 15 rounds of 15,625
batches. Of these, 796 baseline medians exceeded 1.30 times Zend's median.
The largest optimized ratio was 1.226. These groups use a different
baseline and are reported separately from the 1,536 cases above.

Run the property benchmark from the repository root:

```bash
php benchmark/property-access/run.php
```

The property benchmark builds the generated application with `-O3` and LTO.
For meaningful results, link it against a Release build of PHPX as well; a
Debug/`-O0` `libphpx` makes property helper calls several times slower and is
not representative of a release package.
