# Future work on Std container fusion

[Current fusion rules](STD_CONTAINERS.md) · [中文](../zh-cn/STD_CONTAINER_FUSION_ROADMAP.md)

As of phase 25, all three proposals below remain open. The numbers follow the original discussion. Phase 24 is the next candidate for evaluation. Phases 26 and 27 are deferred.

## Phase 24 · Multiple consumers of one result (under consideration)

```php
$selected = $v->filter(fn(int $n): bool => $n > 100);
$count = $selected->count();
$sum = $selected->reduce(fn(int $s, int $n): int => $s + $n, 0);
```

Phase 21 eliminates single-use temporaries. Here TPC still builds a container because two statements read the result. An initial experiment could combine adjacent `count()` and scalar `reduce()` consumers in one loop. This would save storing and rereading the matches. Reading the size of an existing container already takes constant time.

- Check that filtering, reduction, seed evaluation and captures can safely interleave. Preserve the original order if the second consumer depends on the first result or if assignment order, exceptions, aliases or object changes are observable.
- Preserve fixed-width conversions and `float32` rounding at each stage. A consumer that finishes early must not terminate the other consumer or bypass required Native object checks.
- Compare execution time, temporary allocations and peak memory across several match rates before deciding whether to add this analysis.

## Phase 26 · Independent statements and nested blocks (deferred)

```php
$selected = $v->filter(fn(int $n): bool => $n > 100);
$factor = 10;
$result = $selected->map(fn(int $n): int => $n * $factor);
```

Cross-statement fusion currently requires adjacent statements at function scope. Start by considering independent constant assignments, then local statements in one branch or one loop iteration. Prove that intervening statements cannot change the source, captures, slice bounds or exception order. Keep the intermediate result across references, unknown calls, jumps and loop back edges.

## Phase 27 · Reuse repeated filters (deferred)

```php
$count = $v->filter(fn(int $n): bool => $n > 100)->count();
$sum = $v->filter(fn(int $x): bool => $x > 100)
         ->reduce(fn(int $s, int $n): int => $s + $n, 0);
```

The two filters currently execute independently. Consider detecting a common prefix only after phase 24 can share a traversal across consumers. Compare source versions, callback parameter and return types, captured values and iteration order. Even identical callback text cannot justify sharing when a container or object field changes between reads, or an exception is observable.
