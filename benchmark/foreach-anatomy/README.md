# Foreach runtime audit

The latest follow-up is the
[numeric-string arithmetic optimization](../numeric-arithmetic/README.md),
prioritized under the 30% Zend runtime-gap rule.

The next implementation is documented in
[general expression value-capture optimization](VALUE_CAPTURE_OPTIMIZATION.md).

For the follow-up after the general assignment/iterator and append changes,
see [remaining map overhead and lifetime analysis](REMAINING_GAP.md).
The historical measurements below precede those changes.

This audit follows TypePHP `c8bb97e1` and PHPX capacity commit `c276f9d`. It investigates the
integer-array map benchmark that remained slower than Zend after append
capacity prediction. It changes no production compiler or runtime code.

## Findings from generated C++ and native assembly

For `$out[] = $value * 3 + 1`, an array parameter does not establish an integer
element type. TypePHP generates a `Var` iteration target and this body:

```cpp
out.appendValue(((php::Var(((php::Var(value)) * (3L)))) + (1L)));
```

The integer branches already compile to `imul`/`add` with overflow checks. The
normal integer path does not call generic PHP arithmetic functions. Its extra
work includes a value snapshot, intermediate/result `Variant` values, three
out-of-line `Variant` destructor calls in the body, and the generic rvalue
append API. The append API calls another helper, transfers ownership to a
temporary, inserts the zval, and calls that temporary's destructor. Integer
Variants themselves do not require a heap allocation for each value.

The SDK disassembly also shows these dynamic-library boundaries per fetched
value (including tail calls):

```text
generated loop -> nextValue -> next -> nextArraySnapshot
                           -> assignCurrentValue -> Variant::copyFrom
```

`copyFrom` supports string offsets, indirect destinations, typed references,
refcounted old values and pending exceptions. These semantics are necessary in
the general case, but the integer benchmark repeatedly pays their checks.
Array iteration does not invoke object iterator callbacks: the mode dispatch
selects the array path. The cost here is dispatch and general value handling.

The exact PHP 8.5.1 optimized opcodes for the map body are:

```text
FE_FETCH_R  ... CV($value)
MUL         CV($value) int(3)
ADD         ... int(1)
ASSIGN_DIM  CV($out) NEXT
OP_DATA     ...
JMP         ...
```

Zend also implements dynamic types, references, and overflow behavior. Its
handlers operate directly on zvals in VM slots, with inline scalar branches,
rather than the above C++ object/call chain. See the exact release's
[array fetch handler and arithmetic handlers](https://github.com/php/php-src/blob/php-8.5.1/Zend/zend_vm_def.h).
This comparison uses OPcache with JIT disabled.

## Controlled probes

`iterator-probe.cc` is an analysis-only ELF interposition library. It overrides
`ForeachIterator::nextValue` without changing the executable, SDK, class layout,
constructor, destructor, or arithmetic/append code. The loader's bindings were
checked to confirm that the override is used.

- `base` reproduces the original entry body, controlling for interposition.
- `fused` handles the array snapshot in this entry, avoiding intermediate
  calls, and still uses `Variant::copyFrom`.
- `scalar` additionally copies an integer into a plain scalar destination
  directly. References, indirect views, string offsets, and refcounted old
  values retain `copyFrom`; exceptions are still checked.

All cursor positions, holes, lazy keys, and snapshot ownership are preserved.
Non-snapshot array/object modes retain the original path. This is a feasibility
probe, not a production change or a substitute for a full runtime regression.

`append_int` and `map_int` use explicit casts to expose the cost of general
values. Casting before arithmetic changes PHP behavior for floats, numeric
strings and overflow; it is not a proposed compiler transformation. Their
timings cannot be subtracted from the original map to assign exact CPU cost
percentages to each component.

`keys` uses `nextKeyValue`, which the probe does not change. `for` does not use
the iterator. Both are controls for unrelated timing changes.

## Results (2026-12-02)

Environment: GCC 11.4, TypePHP `-O2`, existing PHPX Release library, PHP 8.5.1
Release NTS, OPcache enabled, JIT disabled. The dedicated Docker container had
a 4 GiB hard memory limit, no extra swap, a four-core CPU quota, and serial
native builds. All timed processes in the final batch were pinned to CPU 0.
These are microbenchmarks over packed integer arrays, not an application or
object/string-array performance claim.

The staged SDK was based on PHPX `23ba027` plus the capacity changes committed
in `c276f9d`. Its header, array implementation and iterator implementation
match `c276f9d`. Its `variant.cc` lacks that commit's unrelated boolean array-key
normalization; the measured `copyFrom` implementation is identical. No mutable
PHPX working-tree changes were copied into this SDK.

Each row processes 8,388,608 elements. Times are median process CPU milliseconds
over ten rotating rounds, with no discarded round. A positive final column
means TypePHP takes longer: `(TypePHP / Zend - 1) * 100`.

| Body | Array size | TypePHP ms | Zend ms | TypePHP vs Zend |
| --- | ---: | ---: | ---: | ---: |
| `sum += (int)$value` | 64 | 103.201 | 75.307 | +37.04% |
| `sum += (int)$value` | 4096 | 89.457 | 69.459 | +28.79% |
| `sum += (int)($value * 3 + 1)` | 64 | 152.398 | 96.498 | +57.93% |
| `sum += (int)($value * 3 + 1)` | 4096 | 146.399 | 93.558 | +56.48% |
| `$out[] = $value` | 64 | 197.505 | 121.751 | +62.22% |
| `$out[] = $value` | 4096 | 194.668 | 108.606 | +79.24% |
| `$out[] = (int)$value` | 64 | 143.449 | 141.650 | +1.27% |
| `$out[] = (int)$value` | 4096 | 137.181 | 120.091 | +14.23% |
| `$out[] = $value * 3 + 1` | 64 | 243.298 | 150.106 | +62.08% |
| `$out[] = $value * 3 + 1` | 4096 | 222.048 | 135.820 | +63.49% |
| `$out[] = (int)$value * 3 + 1` (diagnostic) | 64 | 150.981 | 172.346 | -12.40% |
| `$out[] = (int)$value * 3 + 1` (diagnostic) | 4096 | 133.937 | 150.718 | -11.13% |
| Key/value sum | 64 | 148.404 | 123.062 | +20.59% |
| Key/value sum | 4096 | 141.450 | 123.431 | +14.60% |
| Integer `for`, same map | 64 | 70.012 | 131.084 | -46.59% |
| Integer `for`, same map | 4096 | 68.447 | 115.587 | -40.78% |

The array-producing functions already use `withCapacityHint(input.count())`.
The remaining difference is therefore not primarily unaddressed hash-table
resizing. Also, the `for` result cannot be treated as the cost of the same
`foreach`: it uses native integers for arithmetic and append.

The original `benchmark/array-capacity` executable was separately rechecked on
the same CPU with ten alternating native/Zend rounds and 8,388,608 elements:

| Original capacity benchmark | TypePHP ms | Zend ms | TypePHP vs Zend |
| --- | ---: | ---: | ---: |
| Foreach map, size 64 | 233.553 | 144.536 | +61.59% |
| Foreach map, size 4096 | 227.454 | 121.999 | +86.44% |

These 40 samples also passed their checksums. This confirms that the original
large-array gap remains. Do not compare its absolute ratio directly with the
new decomposition driver: their wrappers, checksums and binary layouts differ,
and this machine is shared. Probe improvement percentages below apply only
to the same decomposition executable. The original capacity benchmark's earlier
unfixed-CPU result (+87.27% at size 4096) has not been replaced by a claim of
production improvement.

Same-binary cursor probes (relative changes use `base`, not the separately
linked native entry):

| Body | Size | Base ms | Fused ms | Scalar ms | Scalar vs base | Scalar vs Zend |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Scan | 64 | 90.538 | 73.919 | 56.232 | -37.89% | -25.33% |
| Scan | 4096 | 86.346 | 68.415 | 48.304 | -44.06% | -30.46% |
| Math, no output array | 64 | 145.005 | 128.404 | 106.652 | -26.45% | +10.52% |
| Math, no output array | 4096 | 150.121 | 124.434 | 101.720 | -32.24% | +8.72% |
| Append unchanged value | 64 | 197.030 | 173.886 | 157.335 | -20.15% | +29.23% |
| Append unchanged value | 4096 | 191.416 | 178.358 | 142.082 | -25.77% | +30.82% |
| Math and append | 64 | 247.879 | 215.819 | 188.885 | -23.80% | +25.83% |
| Math and append | 4096 | 218.953 | 214.091 | 185.432 | -15.31% | +36.53% |

Unchanged `keys` and `for` controls vary between -2.54% and +4.23% from `base`
across these probes. The replacement `base` entry also differs from `native`
by up to 12.27% for the smallest scan, so probe percentages are not precise
additive attribution of total CPU time. For the map itself that entry-control
difference is +1.88% at size 64 and -1.39% at size 4096.

An earlier unpinned ten-round batch was kept, including its controls. Its map
penalties were +65.13% (64) and +89.24% (4096); some unchanged controls shifted
by up to 9.11%. The fixed-CPU batch above is the final comparison. Changing
benchmark bodies, binary layout and CPU placement changes absolute ratios;
these batches are not before/after production optimization results.

Validation: all 800 samples in each batch passed the driver's checksum checks.
The original iterator test suite plus five focused probe checks passed in all
four modes (24 tests each). Focused checks cover packed/mixed holes, lazy keys,
source COW mutation, reference sources and destinations, heterogeneous values,
refcounted destination destruction, and typed-reference rejection. Build
memory peaked at about 396 MiB with zero OOM events.

Raw data, generated C++, assembly, loader bindings, optimized opcodes and
validation logs are in
`/tmp/typephp-hotpaths-20261130/foreach-audit-20261202/`.

## Recommended production work

1. In PHPX, fuse array-snapshot advancement and value assignment at the hot
   entry point, and add guarded scalar-destination assignment with the general
   semantics as fallback. Keep substantial implementation in `.cc` files.
   This probe demonstrates useful gains without changing input language rules.
2. Reduce arithmetic snapshot/intermediate wrapper lifetimes for proven-safe
   scalar branches. Retain overflow-to-float, numeric-string and non-integer
   behavior, and preserve operand capture at existing evaluation points.
   Do not infer integer elements from an `array` parameter or insert int casts.
3. Feed a proven scalar result into an efficient checked append path, avoiding
   unnecessary ownership wrappers. Preserve COW, references and append failure
   behavior, including exhausted numeric indices. The current primitive append
   overload alone is not a complete generic replacement.

The first step alone does not eliminate the map gap. The evidence supports
optimizing cursor/value handling and the value-to-append path together; it does
not establish an exact independent percentage for each wrapper or call.

## Reproduction

Use the resource-protected dedicated TypePHP container and a matching Release
NTS PHP/PHPX SDK. Compile with TypePHP `--job 1 -O2` into an external build
directory. Compile each probe sequentially inside that same protected workflow:

```sh
# Repeat with MODE/NAME = 0/base, 1/fused, 2/scalar.
g++ -O3 -std=c++17 -fPIC -shared -DPROBE_MODE="$MODE" \
    $("$PHP_HOME/bin/php-config" --includes) -I"$PHPX_HOME/include" \
    benchmark/foreach-anatomy/iterator-probe.cc \
    -L"$PHPX_HOME/lib" -lphpx -o "$EXTERNAL_PROBE_DIR/$NAME.so"

TYPEPHP_BENCH_CPU=0 bash benchmark/foreach-anatomy/measure.sh \
    "$EXTERNAL_BINARY" "$PHP_HOME/bin/php" "$EXTERNAL_PROBE_DIR" \
    > "$EXTERNAL_RESULTS/pinned.tsv"
python3 benchmark/foreach-anatomy/summarize.py "$EXTERNAL_RESULTS/pinned.tsv"
```

The driver performs ten rotating rounds, each with 8,388,608 input elements,
after warming 2,097,152 elements. It measures process CPU time internally,
excluding startup. No round is discarded. The summarizer validates every
checksum against the expected result and reports CPU-time medians. The
reported checksums sample returned array size/endpoints, not every array
element; separate semantic checks cover cursor behavior.

Keep binaries, generated C++, SDK copies, raw TSV/JSON results and logs outside
the repository.
