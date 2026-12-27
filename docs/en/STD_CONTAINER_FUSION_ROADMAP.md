# Future work on Std container fusion

[Current fusion rules](STD_CONTAINERS.md) · [中文](../zh-cn/STD_CONTAINER_FUSION_ROADMAP.md)

Phase 24 was implemented after phase 25. Phases 26 and 27 remain deferred.

## Phase 24 · Two consumers of one result (implemented)

TPC can now combine two adjacent assignments using `count()` and a scalar `reduce()` in either order, or two independent scalar reductions. See [Compute two statistics in one loop](STD_CONTAINERS.md#compute-two-statistics-in-one-loop) for the supported syntax.

The planner reuses the guarded loop for Vector and one-dimensional Array pipelines. It checks both consumers before generating code, retains each accumulator's storage type and assigns the results in source order. Dependencies through captures or seeds, other uses and observable side effects keep the original evaluation order. Map sources, more than two consumers and early-exit consumers remain outside this optimization.

The [paired benchmark](../../benchmark/container-fusion/README.md) compares identical source programs. Reading the size of an existing container is constant time. Savings come from avoiding the intermediate storage and subsequent reads of selected elements. With two reductions, the loop also removes a second traversal of those elements.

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

The two filters currently execute independently. A future extension could feed a proven common prefix into the phase 24 loop. Compare source versions, callback parameter and return types, captured values and iteration order. Even identical callback text cannot justify sharing when a container or object field changes between reads, or an exception is observable.
