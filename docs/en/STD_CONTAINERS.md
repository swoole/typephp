# Swoole AOT Strongly-Typed High-Performance Containers — Array Access Performance Improved by 10x

This guide covers four C++ containers and their [generic declarations](TYPE_ANNOTATIONS.md). For lists and dictionaries backed by Zend Arrays, see [Typed PHP arrays](TYPED_ARRAYS.md).

> The [glossary](GLOSSARY.md) reserves Native Container for Std Containers of [Native Objects](NATIVE_CLASS_OBJECT.md).
> They use direct C++ storage and support typed reference parameters and both instance and static properties of Native Classes.
> Ordinary local Std Containers typically use PHPX Box. See [object storage and passing](OBJECT_STORAGE_AND_PASSING_MODELS.md).

The Swoole AOT compiler provides PHP with a set of `std` strongly-typed containers for replacing PHP Arrays in some performance-sensitive paths under AOT compile scenarios. They keep access syntax close to PHP while letting the compiler obtain a definite element type, key type, and container structure, thereby generating more direct, lower-overhead C++ code.

## The Problem with PHP Arrays

PHP Array is a very flexible data structure that can serve as a list, a hash table, a dictionary, or a struct:

```php
$data = [];
$data[] = 1;
$data["name"] = "swoole";
$data[10] = new stdClass();
```

This flexibility brings convenience, but it also causes problems in large-scale projects and high-performance scenarios.

### Programming-Convention Problems

The key and value types of a PHP Array are not fixed, which easily leads to implicit conventions:

```php
$user = [
    "id" => 1,
    "name" => "alice",
    "tags" => ["php", "swoole"],
];
```

Structures like this usually rely on comments, documentation, or team conventions to guarantee correctness:

```php
/**
 * @param array{id:int, name:string, tags:string[]} $user
 */
function saveUser(array $user): void
{
}
```

But the runtime does not naturally guarantee:

- `id` is always an int
- `name` always exists
- `tags` is always an array of strings
- whether the array is contiguous
- whether the key is int or string
- whether values of other types are mixed in

This leads to a large amount of defensive code:

```php
if (!isset($user["id"]) || !is_int($user["id"])) {
    throw new InvalidArgumentException("invalid user id");
}
```

In AOT compile scenarios, uncertain types also limit compiler optimization. When the compiler cannot reliably infer the element types inside an array, it can only conservatively generate generic `php::Array` / `php::Var` operations.

### Performance Problems

PHP Array is a generic HashTable suited to dynamic-language semantics, but it is not the optimal data structure for all scenarios.

Typical overheads include:

- each element needs to store zval type information
- key/value are both dynamic structures
- mixing int keys and string keys requires compatibility handling
- element access usually requires hash lookup or indirect access
- the memory layout is not contiguous, resulting in a lower CPU cache hit rate
- the value type is uncertain, possibly requiring dynamic type conversion before computation
- mechanisms such as copy-on-write and reference counting add extra runtime cost

For example:

```php
$sum = 0;
foreach ($numbers as $n) {
    $sum += $n;
}
```

If `$numbers` is an ordinary PHP Array, the compiler cannot confirm that every element is definitely an int. Even if it is known from the business logic to be `int[]`, the underlying code still needs to keep dynamic type handling capability.

## std Strongly-Typed Containers

Swoole AOT provides `std` containers to express "the structure and element type of this container are definite at compile time."

Currently supported:

- `std::array`
- `std::vector`
- `std::orderedMap`
- `std::map`

Their goal is not to fully replace PHP Array, but to be used in performance-sensitive, structurally stable, and clearly-typed code paths.

### Looking up and copying elements

Vector, Array, Map, OrderedMap, List and Dict support the following methods. `K` is the key type and `T` is the element type. Vector, Array and List take `int` indices.

The methods in this table require a fixed number of positional arguments. Named arguments, argument unpacking, call-site `&` and first-class callable syntax such as `$v->copy(...)` are unsupported.

| Method | Behavior |
| --- | --- |
| `count(): int` | Returns the number of entries. For a multidimensional Array, it returns the outer length. |
| `isEmpty(): bool` | Equivalent to `count() === 0`. A fixed Array keeps every slot after `clear()`. |
| `keyExists(K $key): bool` | Checks whether a key or index exists. An existing slot containing `null` counts as present. |
| `contains(T $value): bool` | Scans values using strict comparison. For Map and OrderedMap, use `keyExists()` to search keys. |
| `getOrDefault(K $key, T $default): T` | Returns the default only for a missing key or an out-of-range index. It never inserts an entry. |
| `copy()` | Returns an independent container with the same keys, element type and fixed array shape. |

The one-argument form `contains($value)` checks the element type and compares strictly. List and Dict also support the PHP array form `contains($value, $strict)`, which calls `in_array($value, $array, $strict)`. Pass `false` for loose comparison. C++ containers accept only the one-argument form.

```php
$scores = std::map<string, uint16>(['alice' => 90]);
$backup = $scores->copy();
$scores->clear();
var_dump($scores->isEmpty(), $backup->count());       // true, 1
var_dump($backup->keyExists('alice'));                 // true
var_dump($backup->contains(90));                       // true
echo $backup->getOrDefault('bob', 0);                  // 0
```

Like other method calls, `getOrDefault()` evaluates all arguments, including the default expression even when the key exists. A List may have gaps, so lookups check the actual keys. Each element of a multidimensional Array is a row. A row passed to `contains()` or used as a default must match the element type and remaining dimensions.

Keys and values follow the same type checks and conversions as writes. Known mismatches fail at compile time. Invalid dynamic arguments throw `TypeError`. Conversions to fixed-width integers or `float32` can lose precision, change sign or overflow. Check the range yourself. Reads expose PHP `int` or `float` values.

`copy()` duplicates the container structure. List and Dict use PHP array copy-on-write. Object elements keep their identity, and `contains()` compares objects by identity. Changing an object's properties through the copy affects the original object. Removing an entry from the copy leaves the original container intact. A copy containing Native objects still requires a matching typed destination and cannot be converted to `any`.

### Encoding JSON directly

Vector, fixed Array, Map and OrderedMap support `jsonEncode(int $flags = 0, int $depth = 512): string`. The compiler generates one named C++ function for each concrete container type reached from a call. It reads the storage directly without building a PHP array.

```php
final class Order {
    public int $id = 7;
    public std::vector<int> $items;
}

$order = new Order();
$order->items = std::vector<int>([3, 5]);
$orders = std::vector<Order>([$order]);
echo $orders->jsonEncode(); // [{"id":7,"items":[3,5]}]
```

- Supported values include integers, floats, booleans, strings, multidimensional fixed arrays and ordinary or `#[Native]` classes with a known structure. Only public instance properties are encoded. They may contain further Std containers.
- The compiler checks every reachable output type even for empty containers. It rejects `any`, `mixed`, ordinary PHP arrays, dynamic classes, base classes with subclasses, property read hooks and `JsonSerializable`. Repeated references are allowed. Cycles in the data cause `JSON_ERROR_RECURSION` at runtime.
- Map follows the current hash table traversal order. OrderedMap sorts by key. Neither guarantees insertion order. Empty maps and maps whose keys are exactly `0..n-1` in traversal order produce JSON arrays by default. Other maps produce JSON objects. Use `JSON_FORCE_OBJECT` to force object output.
- As with the PHP array method, encoding failures throw `TypeError` by default. You can pass `JSON_THROW_ON_ERROR` or `JSON_PARTIAL_OUTPUT_ON_ERROR`. The functions `json_encode()` and `json_decode()` keep their existing behavior.

### Taking elements out of a Vector

```php
$v = std::vector<int>([10, 20, 30]);
echo $v->remove(1); // 20
echo $v[1];         // 30
echo $v->pop();     // 30
echo $v->count();   // 1
```

- `pop(): T` removes and returns the last element in O(1) time. An empty Vector throws `UnderflowException`.
- `remove(int $index): T` removes and returns the indexed element, shifting later elements one position toward the front. This takes O(n) time in the worst case. A negative or out-of-range index throws `OutOfBoundsException`.
- Both methods shorten the Vector. `unset($v[$index])` resets the slot and preserves the length. Calling `pop()` or `remove()` on the same Vector during iteration throws `Error`, even through an alias.

### Writing to a Vector and filling arrays

```php
$v = std::vector<uint16>();
$v->reserve(8);
$v->push(10);
$v->push(30);
$v->insert(1, 20);    // [10, 20, 30]
echo $v->first();     // 10
echo $v->last();      // 30
$v->resize(5);        // [10, 20, 30, 0, 0]
$v->fill(7);          // [7, 7, 7, 7, 7]
echo $v->count();     // 5
var_dump($v->capacity() >= 8); // true
```

- `push(T $value): void` is equivalent to `$v[] = $value`. `insert(int $index, T $value): void` shifts later elements one position to the right. Inserting at `count()` appends an element. A negative index or an index greater than `count()` throws `OutOfBoundsException`.
- `resize(int $size): void` changes the length. Shrinking drops trailing elements. Growing adds default values such as `0` for integers and `null` for Native object slots. A negative size throws `ValueError`.
- `capacity(): int` returns the number of elements that fit in the allocated space. `reserve()` reserves space while keeping the current length. Capacity can exceed the requested amount.
- During iteration, do not call `push()`, `insert()` or `resize()` on the same Vector.

Vector and fixed Array both support `first()`, `last()` and `fill()`. The first two read an endpoint without changing the length and throw `UnderflowException` on an empty container. `fill(T $value): void` replaces all existing elements and evaluates its argument once. Passing an object makes every slot refer to that same object.

For multidimensional Arrays, `first()` and `last()` return independent row copies. `fill()` fills every dimension. You can also fill a single row.

```php
$grid = std::array<int16, [2, 3]>();
$grid->fill(-1);
$grid[1]->fill(9);
echo $grid->first()->last(); // -1
echo $grid[1][2];            // 9
```

### Inserting, removing and extracting map entries

```php
$scores = std::orderedMap<string, float32>();
var_dump($scores->insert('bob', 90.5)); // true
var_dump($scores->insert('bob', 80.0)); // false
$scores->insert('alice', 95.0);
$names = $scores->keys();     // std::vector<string>
$points = $scores->values();  // std::vector<float32>
echo $names->first();         // alice
echo $points->last();         // 90.5
var_dump($scores->remove('bob')); // true
var_dump($scores->remove('bob')); // false
```

For Map and OrderedMap, `insert(K $key, T $value): bool` inserts only if the key is missing. An existing key keeps its value and the call returns `false`. Use `$scores[$key] = $value` to overwrite an entry. `remove(K $key): bool` reports whether it removed the key. Both methods are forbidden during iteration.

`keys()` and `values()` create independent `std::vector<K>` and `std::vector<T>` results in iteration order. OrderedMap sorts by key. Map has no guaranteed order. Leave the map unchanged between calls to match up keys and values by index. Both operations take O(n) time and extra space. Use `foreach` for a single pass.

Results retain fixed-width storage. Check ranges before inserting, as a converted key may coincide with an existing key. For Native objects, `values()` copies references and preserves object identity. Receive or pass the result as a matching typed Vector.

### Searching, slicing and sorting

```php
$v = std::vector<int>([10, 20, 30, 40, 50]);
echo $v->indexOf(20);     // 1
echo $v->swapRemove(1);   // 20
// [10, 50, 30, 40]
$v->sort();               // [10, 30, 40, 50]
$tail = $v->slice(-2);    // [40, 50]
$v->reverse();            // [50, 40, 30, 10]
echo $tail->first();      // 40
```

- Vector's `swapRemove(int $index): T` fills the gap with the last element and returns the removed element. It takes O(1) time and can change the order. An invalid index throws `OutOfBoundsException`. Use `remove()` to keep the order.
- On Vector and Array, `indexOf(T $value): int` uses the same comparison as `contains()` and returns the first matching index or `-1`. `reverse(): void` reverses the sequence in place. On multidimensional Arrays these methods search or reverse whole rows along the first dimension.
- On Vector and one-dimensional Array, `slice(int $offset, int $length): std::vector<T>` returns an independent typed Vector. Omit the length to take the rest. A negative offset counts from the end. A negative length excludes that many trailing elements. Out-of-range slices return the available portion or an empty Vector.
- On Vector and one-dimensional Array, `sort(): void` performs a stable, ascending sort in place for numbers, booleans and strings. Strings use byte order. Objects require a comparator. Pass two elements to the comparator and return a negative integer, zero or a positive integer to place the first before the second, keep their relative order or place the second first.

```php
$v = std::vector<int>([1, 3, 2]);
$v->sort(fn(int $a, int $b): int => $b <=> $a);
echo $v->first(); // 3
```

### Aggregates, distinct values and merging

```php
$a = std::array<uint8, 3>([200, 2, 200]);
$v = $a->unique();        // std::vector<uint8> [200, 2]
echo $a->sum();           // 402
$all = $v->merge($a);     // [200, 2, 200, 2, 200]
$v->appendAll($v);        // [200, 2, 200, 2]
```

These methods work on Vector, one-dimensional Array, Map and OrderedMap. Aggregates use map values.

| Method | Behavior |
| --- | --- |
| `sum()` | Accumulates integers as PHP `int` and floating-point values as `float`. An empty container returns zero of the corresponding type. Integer overflow throws `ArithmeticError`. |
| `min()`, `max()` | Compare numbers, booleans or strings using the default `sort()` ordering. An empty container throws `ValueError`. |
| `unique()` | Accepts the same types as `min()`. Keeps the first occurrence of each value in iteration order, comparing strings byte for byte. Sequences return a reindexed Vector. Maps keep their kind and the key of each first occurrence. Map iteration order is unspecified. |
| `column('id')` | Reads a public instance property of a regular or `#[Native]` class in iteration order. Returns a Vector of the declared PHP scalar type. Use a string literal naming a non-nullable `int`, `float`, `bool` or `string` property. |
| `merge($other)` | Concatenates any combination of Vector and one-dimensional Array into a new Vector. Two maps of the same kind retain their keys, including integer keys. The right side wins on duplicates. Key and value types and storage widths must match. Objects retain their identity. |
| `appendAll($other): void` | Appends a Vector or one-dimensional Array to a Vector with matching element type and storage width. Appending the same Vector through any alias copies its original elements once. |

### Filtering, mapping and reducing with typed callbacks

```php
$numbers = std::vector<uint8>([1, 2, 3, 4]);
$scores = $numbers
    ->filter(fn(int $n): bool => $n > 2)
    ->map(fn(int $n): int => $n * 100);
$total = $scores->reduce(fn(int $sum, int $n): int => $sum + $n, 0);
echo $total; // 700
```

| Method | Callback signature | Result |
| --- | --- | --- |
| `filter($predicate)` | `std::func<(T): bool>` | Keeps elements for which the predicate returns `true`, preserving their storage type. |
| `map($transform)` | `std::func<(T): U>` | Builds a new container with element type `U` from the callback results. |
| `reduce($combine, $initial)` | `std::func<(A, T): A>` | Passes the accumulator and each element to the callback in turn. Returns the final accumulator, or the initial value for an empty container. |
| `removeIf($predicate): int` | `std::func<(T): bool>` | Removes matching values and returns the number removed. Preserves Vector order and surviving map keys. Fixed-size Array does not support removal. |
| `transform($transform): void` | `std::func<(T): T>` | Updates values in place, retaining keys, size and element storage. An explicit return width must match the element width. |

All aliases see updates from `removeIf()` and `transform()`. Both finish all callbacks before writing changes. They buffer removal flags or keys and transformed values respectively, using up to O(n) extra space. If a callback throws, the algorithm skips its writes. The callback’s own side effects remain.

For Vector and one-dimensional Array, `filter()` and `map()` return new Vectors. Map and OrderedMap preserve their container kind, keys and key storage. The callback receives only the value. `reduce()` follows iteration order, so use an ordered container when order matters. List and Dict keep their PHP array methods.

Pass a closure or a `std::func` with a known signature. The compiler checks arity, parameter types and return type. Reference parameters are unsupported. In `reduce()`, the initial value, accumulator parameter and result must agree on the PHP type. In `std::func` signatures, use `int` for fixed-width integer parameters and `float` for `float32`. In the example, filtering preserves `uint8`. Mapping produces a `std::vector<int>` that can hold `300` and `400`.

Native objects compare by identity. Slicing and filtering keep references to the original objects. A callback with a Native class in its signature receives Native objects directly. Results containing Native objects still require a matching typed container. Passing a `null` slot to a non-null Native object parameter throws `Error`.

Avoid modifying the source in a callback. Structural changes to the source Vector or map are forbidden during iteration and callbacks, including through aliases. If a comparator throws, the sort leaves the order intact. Side effects of the callback itself remain.

### Compile-time inline closures

For an arrow function or anonymous function passed directly to `filter()`, `map()`, `reduce()`, `removeIf()`, `transform()` or `sort()`, TypePHP can emit a local C++ lambda when the signature is known, the callback stays within the call and the captures are supported. No extra annotation is required. The algorithm calls the lambda directly, skipping ZendVM dispatch for each element. The C++ compiler decides whether to expand the body at the call site.

```php
$v = std::vector<uint8>([1, 2, 3, 255]);
$result = $v->filter(fn(int $n): bool => $n > 2)
            ->map(fn(int $n): int => $n * 10);
echo $result->last(); // 2550
```

The lambda receives the element in its storage type. Expressions in the body retain TypePHP arithmetic semantics.

| Element | PHP parameter | C++ input | Behavior in the body |
| --- | --- | --- | --- |
| Fixed-width integer | `int` or the exact integer type | Matching integer type such as `uint8_t` | Uses PHP `int` arithmetic, including the existing signed conversion for high `uint64` values. |
| `float32` | `float` or `float32` | `float` | Uses PHP `float` precision for arithmetic. Precision lost when storing the value cannot be recovered. |
| Native class `Item` | `Item` | Native object pointer | Preserves identity and non-null checks. Property updates affect the original object. |

In the example, `filter()` preserves `uint8` and `map()` returns `std::vector<int>` as declared. Known scalar and Native object results return directly. Dynamic expressions retain return type checks.

#### Explicit widths

```php
$v = std::vector<uint8>([100, 200]);
$wide = $v->map(fn(uint8 $n): int => $n * 10);    // [1000, 2000]
$bytes = $v->map(fn(uint8 $n): uint8 => $n * 10); // [232, 208]
$sum = $v->reduce(fn(uint16 $a, uint8 $n): uint16 => $a + $n, 0); // 300
```

- Fixed-width declarations are limited to Native properties, C++ Std containers and direct inline callbacks for their algorithms. Element parameters can use `int` or `float`. An explicit width must match the stored value type exactly, including signedness. Maps pass only the value.
- Widths govern input and return storage. Arithmetic and local assignments still use `int` or `float`. The declared or inferred return type determines the mapped element type. The second mapping converts each result to `uint8` on return. You are responsible for preventing truncation, overflow, sign changes and loss of `float32` precision.
- By default, `reduce()` uses the type of the initial value. To select an accumulator width, declare the same fixed-width type on the first parameter and the return. TypePHP converts the initial value and each step’s result to that type. The initial conversion also applies to empty containers. PHP receives an `int` or `float`.
- The `filter()` predicate must return `bool` and the `sort()` comparator must return `int`. A fixed-width signature requires an inline closure written directly in the algorithm call. Reference captures, binding `$this`, stored closures, `std::func` and `std::thread()` entry points cannot use these signatures. Compilation fails if inlining is unavailable.
- Explicit widths require native scalar arithmetic for the corresponding type. `varint_types` and `bigint_types` exclude fixed-width integer parameters and results. `decimal_types` excludes `float32` parameters and results.
- Without explicit widths you can reuse a matching `std::func`. The compiler rejects PHP `callable` values with unknown signatures, function name strings and ordinary invokable objects.

By-value captures take a snapshot when the closure is created. Inline closures can capture a Native object by value, keeping a reference to the same object. Reference captures, binding `$this` and callbacks forwarded through variables follow existing closure and `std::func` rules and restrictions. Functions called inside the closure follow their own dispatch rules.

### Algorithm fusion

[Future work on sharing traversals and extending fusion across statements](STD_CONTAINER_FUSION_ROADMAP.md)

TPC can combine two or more consecutive `filter()` and `map()` calls on a Vector or a one-dimensional Array into one traversal. The methods can repeat in any order. No annotation is required. TPC can also fuse `slice()` when it can determine the range or count matches as it scans.

```php
$v = std::vector<uint8>([100, 200]);
$result = $v->map(fn(uint8 $n): uint8 => $n * 10)
            ->filter(fn(uint8 $n): bool => $n > 220)
            ->map(fn(uint8 $n): uint16 => $n * 2);
echo $result->first(); // 464
```

Each element passes through the stages in order. A failed predicate skips the remaining stages for that element. Only the final Vector is built. Each `map()` still converts its result before the next stage. Here `1000` and `2000` become `232` and `208` in `uint8` storage, so only `232` passes the filter. A `float32` return similarly rounds to single precision before the next stage uses PHP `float` arithmetic.

- Fusion requires inline callbacks with known signatures. Use arrow functions or anonymous functions containing a single `return`. They may capture statically typed local scalars by value. Examples include numeric addition, subtraction, multiplication, division, integer remainder, comparisons and boolean operations. Native integer `/` and `%` accept variable divisors. Fusion adds no runtime zero checks. Ensure divisors are nonzero to avoid a possible process termination.
- Function calls, property writes, reference captures, dynamic types, potentially throwing operations and forwarded `std::func` callbacks prevent fusion across that step. See the rules for Native property reads below. The usual signature checks still apply.
- TPC fuses stages only when it can prove that reordering is safe. Otherwise the preceding stage finishes before the next one starts, preserving the order of effects, captures and exceptions. A local name alone does not force TPC to build an intermediate container.
- The output Vector normally reserves space for the input length. It grows on demand if a filter precedes another stage and the final elements are wider than the input elements. Its `capacity()` may differ from a staged result. Use `count()` for the number of elements.

In a local benchmark with 1,048,576 `uint16` elements, `filter → map` took 2.533 ms instead of 4.114 ms (1.62× speedup). The five-stage `map → filter → map → filter → map` took 2.187 ms instead of 9.529 ms (4.36×). These results are from Windows x64 with MSVC `/O2`. Gains depend on the platform, filter selectivity and callback cost. See the [benchmark and reproduction steps](../../benchmark/container-fusion/README.md).

#### Name intermediate results across statements

You can split a chain across adjacent statements to give each step a name. For example, select prices of at least 30, subtract 5 from each and add the discounted prices.

```php
$prices = std::vector<int>([10, 20, 30, 40]);
$selected = $prices->filter(fn(int $n): bool => $n >= 30);
$discounted = $selected->map(fn(int $n): int => $n - 5);
$total = $discounted->reduce(fn(int $sum, int $n): int => $sum + $n, 0);
echo $total; // 60
```

The result is `25 + 35 = 60`. Each intermediate variable is read exactly once, in the very next statement. TPC can perform the filter, map and sum in a single traversal without building `$selected` or `$discounted`.

- Start with a named Std container, such as a local Vector or a typed Map parameter. In the outer body of a function or method, assign the results of `filter()`, `map()`, `slice()`, `keys()` or `values()` to fresh local variables. The usual fusion rules still apply.
- The next statement can assign another result to a fresh local, return it or iterate with an eligible by-value `foreach`. Direct queries, indexed reads and the built-in `count()` also work. For example, `return count($selected);` immediately after the first filter counts matches without a Vector.
- TPC keeps the result if you pass it to a function, capture it, reassign it or insert another statement before its use. A second read normally keeps the result, with the exception of the paired statistics below. Stages with side effects retain their evaluation order. This optimization does not cross control-flow boundaries or run inside nested blocks, closures, generators or debug builds.
- Each step still performs its declared fixed-width conversion or `float32` rounding. Native objects keep their identity and required checks. A hash Map rebuild is preserved when it can change the observed order.

In a Windows x64 benchmark with 131,072 IDs, splitting a filter, capped map and sum across adjacent statements ran 6.38× faster than with the previous compiler. Filtering Native objects and reading the first match at ID 1,024 ran 30.15× faster, including pointer checks. Both figures are median speedups over 15 paired runs.

#### Compute two statistics in one loop

If you need both the number of qualifying prices and their total, put the two assignments immediately after the filter.

```php
$prices = std::vector<int>([10, 20, 30, 40]);
$selected = $prices->filter(fn(int $price): bool => $price >= 30);
$count = $selected->count();
$total = $selected->reduce(fn(int $sum, int $price): int => $sum + $price, 0);
var_dump($count, $total); // 2, 70
```

The prices `30` and `40` qualify. TPC can increment the count and update the sum for each match without storing the selected prices. The original three statements still determine when the two results become available.

- Start from a named Vector or one-dimensional Array. At the top level of a function or method, assign a chain of `filter()`, `map()` or `slice()` calls to a fresh local. Use it exactly twice in the next two statements, assigning each statistic to a different fresh local.
- Combine `count()` and a scalar `reduce()` in either order, or use two independent scalar reductions. The single-argument built-in `count($selected)` also works. Each reducer keeps its own seed, element order, fixed-width conversions and `float32` rounding. An empty result leaves both accumulators at their converted initial values.
- Use pure inline callbacks. Read-only Native object fields are supported. Required null checks stay in place and an object can occur in more than one slot. A negative slice may still need a preliminary pass to locate the requested range.
- If the second calculation uses `$count` as its initial value or captures it, TPC completes the first calculation before starting the second. It also keeps the intermediate container for a third use, intervening statements, observable side effects, Map or OrderedMap sources and short-circuit consumers such as `first()`.

On Windows x64 with MSVC `/O2`, filtering 131,072 `uint16` values with about half matching made count plus sum 8.65× faster and sum plus sum of squares 1.48× faster. These are median speedups from 15 paired runs of the same source with and without this optimization.

#### Choose a value with a ternary expression

To cap positive values at 100 before summing them, use a ternary in `map()`. The limit can be a typed local captured by value.

```php
$values = std::vector<int>([-2, 0, 3, 125]);
$limit = 100;
$total = $values->filter(fn(int $n): bool => $n > 0)
                ->map(fn(int $n): int => $n > $limit ? $limit : $n)
                ->reduce(fn(int $sum, int $n): int => $sum + $n, 0);
echo $total; // 103
```

The filter keeps `3` and `125`. The map keeps `3` and replaces `125` with `100`. The reducer adds them during the same traversal, without allocating intermediate Vectors.

- An inline `filter()`, `map()` or `reduce()` callback can use `condition ? a : b`, nested ternaries or the shorthand `$x ?: $fallback`. The shorthand keeps `$x` when it is truthy. The condition is evaluated once and only the selected branch runs.
- TPC checks the condition and both branches for side effects. Both results must have the same known scalar type. For example, use `0.0` with a `float` branch. A function call or a property write in either branch keeps that stage separate, even when a later query needs only the first result.
- A declared `uint8` result still narrows and `float32` still rounds before the next stage. Conditions may read eligible Native object fields. Required object checks still run. A conditional that selects different objects falls outside these fusion rules.

In a Windows x64 benchmark with 131,072 `uint16` IDs, filtering odd IDs, capping each at 32,767 and summing them was 9.32× faster with fusion. Applying the same operations to Native object fields was 4.73× faster. Both figures are median speedups across 15 paired runs.

#### Reduce or count without building a Vector

Append `reduce()` or `count()` to one or more `filter()` or `map()` calls when you need only a scalar result. Under the fusion rules above, TPC traverses the source at most once and allocates no result Vector.

```php
$bytes = std::vector<uint8>([100, 200, 1]);
$sum = $bytes->map(fn(uint8 $n): uint8 => $n * 10)
             ->filter(fn(uint8 $n): bool => $n > 200)
             ->reduce(fn(uint16 $s, uint8 $n): uint16 => $s + $n, 0);
$count = $bytes->filter(fn(uint8 $n): bool => $n >= 100)->count();
echo $sum, ' ', $count; // 440 2
```

The mapped values are `232`, `208` and `10`. The first two pass the filter and are added in input order. The initial value and each subsequent result are converted to the accumulator's storage type, including fixed-width truncation and `float32` rounding. If the input is empty or no element passes the filter, `reduce()` returns the converted initial value and `count()` returns `0`.

The reducer must also be an inline callback without side effects. A literal or a statically typed local scalar works as the initial value. If a function computes that value, TPC finishes the preceding transforms before calling the function to preserve evaluation order.

In the same benchmark, the baseline already fused `filter → map` and stored the resulting Vector in a local variable. Chaining `reduce()` directly reduced the time from 2.821 ms to 0.860 ms (3.28×). Chaining `count()` reduced it from 2.325 ms to 0.533 ms (4.36×).

#### Count a pipeline with the built-in `count()`

Use `count($pipeline)` or `$pipeline->count()` directly on a Std container pipeline. TPC can fuse both forms under the same conditions.

```php
$ids = std::vector<uint16>([1, 2, 3, 4, 5, 6]);
$n = count($ids->filter(fn(uint16 $id): bool => $id % 2 === 1)
               ->slice(1, 2));
echo $n; // 2
```

The filter keeps `1`, `3` and `5`. The slice skips the first match, so `count()` returns `2` without building either result Vector.

- This applies to the single-argument built-in `count()` on a Vector, a one-dimensional Array, a Map or an OrderedMap. For example, `count($map->values()->filter(...))` counts matching values without a separate projection Vector.
- TPC may skip a pure `map()` whose values are unused. If a later filter reads those values, fixed-width conversions and `float32` rounding still happen before the filter. Required Native object checks still run, even outside a requested page.
- A callback that changes an object still runs. Two independent statistics can share a traversal under the rules above. Ordinary PHP arrays, `Countable` objects and two-argument `count()` keep their existing behavior.

In a Windows x64 benchmark with 131,072 elements, counting odd `uint16` values was 4.55× faster and counting Native objects with odd IDs was 3.41× faster than building a filtered Vector first. These are median speedups across 15 paired runs.

#### Stop counting once the comparison is decided

If you only need to know whether enough elements match, compare the count directly. TPC can stop when further matches cannot change the answer.

```php
$scores = std::vector<int>([60, 90, 85, 75, 95]);
$enough = $scores->filter(fn(int $n): bool => $n >= 80)->count() >= 2;
$exact = count($scores->filter(fn(int $n): bool => $n >= 80)) === 2;
var_dump($enough, $exact); // true, false
```

The first query stops at `85`, the second passing score. The equality test must check for a third match. It stops at `95` and returns `false`. If exactly two scores pass, the equality test must finish the input.

| Comparison | Earliest stopping point |
| --- | --- |
| `> 0`, `=== 0`, `!== 0` | First match |
| `>= 10`, `< 10` | Tenth match |
| `> 10`, `<= 10`, `== 10`, `!= 10`, `=== 10`, `!== 10` | Eleventh match |

- Both `->count()` and the single-argument built-in `count()` work with a non-negative integer literal on either side, including `2 <= count($selected)`. A single-use result from the preceding statement can also fuse. Comparing a separately stored count or a variable threshold keeps ordinary counting.
- The same rules apply to eligible Vector, one-dimensional Array, Map and OrderedMap pipelines. Only elements that survive the filters and slices count. Fixed-width conversions and `float32` rounding still occur before a filter uses the value.
- TPC keeps calls with side effects and operations that could trap. Native inputs that may contain null slots still need validation before early exit. A negative slice may also require a separate pass. Plain PHP arrays, `Countable` and two-argument `count()` keep their usual behavior.

On Windows x64 with MSVC `/O2`, testing `>= 10` near the start of 131,072 `uint32` values was 302.92× faster than counting all matches. When matches were confined to the last 15 positions, the speedup was 1.08×. These are medians of 15 paired runs.

#### When TPC can skip a map

A pure `map()` changes values but preserves the number of elements and their keys. TPC checks the callback signature and fixed-width types first, then looks at which values the rest of the chain uses.

```php
$v = std::vector<uint8>([100, 200, 1]);
$total = $v->map(fn(uint8 $n): uint8 => $n * 10)->count();
$kept = $v->filter(fn(uint8 $n): bool => $n >= 100)
          ->map(fn(uint8 $n): uint8 => $n * 10)->count();
$large = $v->map(fn(uint8 $n): uint8 => $n * 10)
           ->filter(fn(uint8 $n): bool => $n > 220)->count();
echo $total, ' ', $kept, ' ', $large; // 3 2 1
```

- `$total` reads the source size directly in O(1). No loop or mapping callback is generated. The same applies to `map(...)->isEmpty()`. With `map(...)->slice(1, 2)->count()`, TPC computes the slice bounds without reading any elements.
- `$kept` runs only the filter and counts its matches. The multiplication cannot affect that count.
- `$large` needs the mapped values. Conversion to `uint8` gives `232`, `208` and `10`. Only `232` passes the filter. A `float32` result likewise rounds before a later predicate reads it.

`keyExists()` also needs no mapped value when the mapping cannot affect the key or position being tested. For example, `$prices->map(...)->keyExists('tea')` can check the original key. An OrderedMap followed by `keys()` can skip a value-only mapping. TPC still preserves hash table rebuilds when their iteration order is observable.

This optimization applies to eligible inline callbacks. Calls with side effects, forwarded `std::func` callbacks and necessary Native object parameter checks stay in place. TPC conservatively retains maps containing division or remainder and adds no zero checks. A stored intermediate Vector still contains the mapped values. See `benchmark/container-fusion/map-elision-workload.php` for a comparison with the previous fused implementation.

#### Slice before or after filtering

TPC can fuse `slice()` with other operations on a Vector or a one-dimensional Array. The position of the slice determines what its offset counts.

```php
$v = std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8]);
$sum = $v->slice(-4, -1)->reduce(fn(int $s, int $n): int => $s + $n, 0);
echo $sum; // 18

$page = $v->filter(fn(int $n): bool => $n % 2 === 0)
          ->slice(1, 2)
          ->map(fn(int $n): int => $n * 10);
// [40, 60]
```

- **Before the first filter**, the size is known. TPC can use integer locals, negative offsets and negative lengths. The sum reads only `5, 6, 7`. Consecutive slices narrow the same range. A direct `slice($offset, $length)->count()` or `slice($offset, $length)->isEmpty()` can use the bounds alone.
- **After a filter**, the offset counts matching elements. With nonnegative bounds, the second chain skips `2`, maps `4` and `6`, then stops before reading `7`. Each slice counts only the elements that reach it. Omitting the length takes the rest.

You can chain further transformations, a reduction or a query. Each `map()` still narrows fixed-width results and rounds `float32` at the same point. A slice that you reuse is an independent Vector. Native elements retain their object identity. TPC can slice a Native source before or after a pure filter. A slice before the filter counts input positions. A slice after it counts matches.

In the `slice-workload.php` benchmark, summing the middle half was 2.36× faster. Filtering even numbers and summing an early page was 35.39× faster, compared with 1.11× for the last page. Both pages contain 8,192 elements. Only the early page avoids most of the scan.

#### Use runtime pagination parameters

You can pass `int` parameters or local variables directly to `slice()` after filtering. In native integer mode TPC also recognizes simple addition, subtraction and multiplication. This example numbers pages from 1.

```php
function evenPage(std::vector<int> $v, int $page, int $size): std::vector<int> {
    return $v->filter(fn(int $n): bool => $n % 2 === 0)
             ->slice(($page - 1) * $size, $size)
             ->map(fn(int $n): int => $n * 10);
}

function main(): void {
    $v = std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8]);
    $result = evenPage($v, 2, 2);
    echo $result->first(), ' ', $result->last(); // 60 80
}
```

TPC evaluates each bound once before the traversal. For page 2 the offset is 2. The filter skips past the first two matches (`2` and `4`), then `map()` processes `6` and `8`. With nonnegative bounds, no intermediate Vector is needed. A zero length gives an empty page. Omitting the length keeps all remaining matches.

Signed bounds work with integer literals and typed local integers. Arguments with side effects, such as `slice($i++, $size)`, keep their original evaluation order and prevent fusion across the slice.

#### Take the last matches

A negative offset counts from the end of the **filtered result**. A negative length excludes that many matches from the end. Both preserve the original order.

```php
$v = std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8, 9]);
$tail = $v->filter(fn(int $n): bool => $n % 2 === 0)->slice(-2);
$middle = $v->filter(fn(int $n): bool => $n % 2 === 0)->slice(-3, -1);
echo $tail[0], ' ', $tail[1], "\n";     // 6 8
echo $middle[0], ' ', $middle[1], "\n"; // 4 6
```

The matches are `2, 4, 6, 8`. The first slice keeps the last two. The second starts at `4` and drops the last match, `8`. A zero length yields an empty Vector. If the negative offset goes past the beginning, the slice starts at the first match.

- For the first slice after filtering a Vector, one-dimensional Array or OrderedMap projection, TPC can scan backwards to locate the boundary and then process the selected range forwards. With `slice(0, -2)`, finding the cutoff can be quick, but consuming the retained prefix may still take a full scan.
- A hash Map projection only supports forward iteration. A later slice may also depend on earlier slice counters. In these cases TPC counts matches in a separate pass, then applies the bounds without storing every match. Each stage uses its own positions.
- TPC may repeat a pure filter and the maps that feed it. Each step keeps its fixed-width conversions and `float32` rounding. TPC checks the input slots of a Native callback before locating the tail. Callbacks with side effects or potentially trapping arithmetic keep their evaluation order.

A following `reduce()`, query, indexed read or eligible `foreach` can consume the slice directly. Reusing the result keeps an independent Vector containing only the selected values.

In a local MSVC `/O2` benchmark with 262,144 `uint16` inputs, summing the last 1,024 even numbers took 6.995 µs instead of 691.670 µs. Summing all but the last 1,024 took 568.090 µs instead of 1,330.175 µs. Gains depend on the number and distribution of matches.

#### Stop searching once the result is known

After one or more `filter()` or `map()` calls, these queries can skip the remaining elements when the pipeline meets the fusion rules. They allocate no result Vector.

| Query | When the search stops | No match |
| --- | --- | --- |
| `first()` | The first element passes all filters, scanning from the front | Throws `UnderflowException` |
| `last()` | The first element passes all filters, scanning from the back | Throws `UnderflowException` |
| `isEmpty()` | Any element passes all filters, returning `false` | Returns `true` |
| `contains($value)` | A result equals the search value, returning `true` | Returns `false` |
| `indexOf($value)` | A result equals the search value, returning its position in the result sequence | Returns `-1` |
| `keyExists($key)` | The position or key exists in the result | Returns `false` |
| `getOrDefault($key, $default)` | The position or key is found, returning its value | Returns the converted default |

```php
$values = std::vector<uint8>([1, 100, 2, 200]);
$index = $values->filter(fn(uint8 $n): bool => $n >= 100)
                ->map(fn(uint8 $n): uint8 => $n * 10)
                ->indexOf(208);
echo $index; // 1
```

The filter keeps `100` and `200`. Multiplication by 10 followed by conversion to `uint8` produces `232` and `208`. The zero-based position of `208` is `1`. Both `contains()` and `indexOf()` convert the search value to the final element storage type and use the usual container comparison rules.

If a function supplies the search value, TPC finishes the preceding transforms before calling it. Callbacks with side effects still run in the original order, even when a match occurs early.

#### Look up a position or a key

```php
$v = std::vector<int>([1, 2, 3, 4, 5, 6]);
$value = $v->filter(fn(int $n): bool => $n % 2 === 0)
           ->map(fn(int $n): int => $n * 10)
           ->getOrDefault(1, -1);
$found = $v->filter(fn(int $n): bool => $n % 2 === 0)->keyExists(3);
var_dump($value, $found); // int(40), bool(false)

$prices = std::map<string, int>();
$prices['tea'] = 12;
$price = $prices->filter(fn(int $n): bool => $n >= 10)
                ->getOrDefault('tea', 0);
echo $price; // 12
```

For a Vector or a one-dimensional Array, positions start at zero in the **result**. The first query skips `2`, maps `4` to `40` and stops there. The second asks for a fourth even number. There are only three. Negative indices are out of range.

- With only `map()` and `slice()`, TPC can locate a position directly. `keyExists()` needs only the bounds. After filtering, only values that reach the query advance its position.
- On Map and OrderedMap, `filter()` and `map()` preserve keys. TPC can find `'tea'` first and test just its value. After `keys()` or `values()`, the argument is a position in iteration order. TPC preserves any hash table rebuild needed to keep that order.
- `getOrDefault()` evaluates the key first and the default once, even on a hit. The default converts to the final storage type, including fixed-width integers and `float32`. Calls or mutations in either argument keep the query staged. If Native slots may be null, TPC checks the first object callback’s input before looking up the key.

In `benchmark/container-fusion/lookup-workload.php`, the early-hit case inspected only 16,385 of 1,048,576 inputs. It was 197.96× faster for `getOrDefault()` and 149.01× faster for `keyExists()`. A miss requiring the entire scan was 2.85× and 2.39× faster, respectively. The gain depends on how soon the requested position is reached.

#### Process Map and OrderedMap keys or values directly

Chain algorithms after `keys()` or `values()` when you only need to consume the keys or values. For scalar containers, TPC can read entries directly and skip the intermediate Vector. If you reuse the result of `keys()` or `values()`, it remains an independent Vector.

```php
$prices = std::orderedMap<string, uint16>();
$prices['pear'] = 8;
$prices['apple'] = 12;
$prices['lime'] = 3;

$names = $prices->filter(fn(uint16 $p): bool => $p >= 8)->keys();
echo $names->first(); // apple

$total = $prices->values()
                ->map(fn(uint16 $p): uint16 => $p * 2)
                ->reduce(fn(int $sum, uint16 $p): int => $sum + $p, 0);
echo $total; // 46
```

The first pipeline visits prices in key order and writes matching keys directly to the result Vector. The second reads each price, doubles it and adds it to the total without a temporary container. Fixed-width callback parameters must match the current element storage. Use the key type after `keys()` and the value type after `values()`.

| Pipeline | Fusion rules |
| --- | --- |
| Map or OrderedMap starting with `keys()` or `values()` | Subsequent slices, filters, maps, reductions, counts and queries can fuse. Calls such as `keys()->count()` and `values()->isEmpty()` read the source size directly. |
| OrderedMap starting with `filter()` or `map()` | Process values in key order, preserving the original keys and their storage type. You can continue with a reduction, a query or a projection of keys or values. |
| Map starting with `filter()` or `map()` | A final `count()`, `isEmpty()`, `contains()`, `keyExists()` or `getOrDefault()` can skip intermediate maps. Other pipelines retain rebuilds that may change iteration order. A subsequent projection can still fuse with later operations. |

Map has no fixed iteration order. `$map->values()->last()` returns the last value in the current iteration order and requires a full forward scan. Use OrderedMap when key order matters. Dynamic values and callbacks with side effects retain staged execution.

#### Slice projected keys or values

Chain `slice()` directly after `keys()` or `values()` to take a page without copying the entire projection. The offset is a zero-based integer position, even when the map uses string keys. The length counts entries.

```php
$prices = std::orderedMap<string, uint16>();
$prices['tea'] = 12;
$prices['apple'] = 8;
$prices['milk'] = 10;
$prices['pear'] = 9;

$page = $prices->keys()->slice(1, 2);
echo $page->first(), ' ', $page->last(), "\n"; // milk pear

$total = $prices->values()->slice(-2)
                ->reduce(fn(int $sum, uint16 $n): int => $sum + $n, 0);
echo $total; // 21
```

OrderedMap visits `apple`, `milk`, `pear`, `tea` in key order. The page is an independent Vector containing `milk` and `pear`. The sum reads the last two prices (`9 + 12`) without creating either a full projection or a page Vector.

- **Map** uses the table's current iteration order. It skips entries from the beginning and can stop when the page is full. Taking the last page can still require a full scan. If a preceding operation rebuilds the hash table, TPC preserves that rebuild before choosing positions.
- **OrderedMap** can seek from the nearer end when the bounds are known, keeping the same result order. A plain `keys()->slice(1, 2)->count()` can use the size alone on either map.
- Before filtering, negative offsets and lengths are relative to the projection size. After filtering, positions count matches. The same [runtime pagination rules](#use-runtime-pagination-parameters) apply. An argument with side effects keeps the original evaluation order.
- A slice of Native values keeps the same object references. TPC preserves Native parameter checks even for entries outside the requested page.

In `benchmark/container-fusion/projection-slice-workload.php`, summing a page of 1,024 out of 65,536 entries was 41.13× faster for an early Map page and 1.23× faster for its last page. The corresponding OrderedMap results were 72.61× and 60.14×. These measurements depend on the table layout and page position.

#### Read one result with `[]`

Use a subscript when the position or key must exist. TPC can read the requested element directly without allocating the result container.

```php
$v = std::vector<uint8>([1, 100, 2, 200]);
$first = $v->map(fn(uint8 $n): uint8 => $n * 10)[1];
$second = $v->filter(fn(uint8 $n): bool => $n >= 100)
            ->map(fn(uint8 $n): uint8 => $n * 10)[1];
echo $first, ' ', $second, "\n"; // 232 208
```

The first read maps only the element at index `1`. The second counts matches from zero, so index `1` selects `200`. The `uint8` return type narrows both products before the read. Each `float32` stage keeps its usual rounding.

- On a Vector or a one-dimensional Array, `map()` preserves positions. A slice before filtering adjusts the starting position. With a fixed number of stages, these reads take constant time. After `filter()`, TPC scans until it finds the requested match.
- Map and OrderedMap transformations that preserve keys look up the original key and test that entry. After `keys()` or `values()`, `[1]` means the second entry in iteration order. A hash Map rebuild that can change this order still runs first.
- An invalid sequence index raises `Error` with the index and the actual result size. Even a negative index may require counting all matches. A missing or filtered-out map key raises `Error` as well. Use `getOrDefault()` for an expected miss.

Fusion requires pure inline callbacks and a side-effect-free subscript, such as a literal or a typed local. For `[$i++]` or `[nextIndex()]`, TPC finishes the chain before evaluating the index. Potentially null Native slots retain eager checks. Writes and reference operations keep their existing rules.

On Windows x64 with MSVC `/O2`, reading one `map()` result from 262,144 `uint16` elements took 29.7 ns instead of 848.9 µs. With a filter keeping even numbers, reading near index 1,024 took 1.83 µs instead of 791.46 µs. Near the end it took 253.98 µs instead of 752.04 µs. Each query ran the chain again.

#### Iterate directly with `foreach`

When the loop only needs a running total or the first few matches, put the chain directly in `foreach`. TPC can run the transforms and the loop body in one pass without building the result container.

```php
$v = std::vector<uint8>([1, 100, 2, 200, 3]);
$sum = 0;
foreach ($v->filter(fn(uint8 $n): bool => $n >= 100)
           ->map(fn(uint8 $n): uint8 => $n * 10) as $i => $value) {
    $sum += $value;
    if ($i === 1) {
        break;
    }
}
echo $sum, "\n"; // 440
```

The first two matches are `100` and `200`. The `uint8` return type narrows their products to `232` and `208` before the loop adds them. Each `float32` stage likewise rounds its result. Captures are taken before iteration, even if the loop changes the captured variable later.

- A Vector, a one-dimensional Array or a `keys()` / `values()` projection gets consecutive indices starting at zero. A rejected element takes no index. `continue` consumes the current index. A keyed OrderedMap keeps its original keys.
- `break` and `return` stop the traversal immediately. An empty result leaves existing key and value variables unchanged.
- TPC requires pure inline callbacks and a by-value loop. The body may work with local scalars and read scalar fields of the current Native object. A fused loop can use runtime or negative slice bounds before and after filtering.

If the body calls a function, prints output or writes through an alias, TPC finishes the chain first. For example, clearing the source inside the loop does not remove pending results. Potentially null Native slots also keep eager checks, so `break` cannot hide an uninitialized slot. Rebuilding a hash Map can reorder entries, so project its keys or values first to iterate directly in the current order.

On Windows x64 with MSVC `/O2`, summing all matches from 262,144 `uint16` inputs took 371.673 µs compared with 639.122 µs when the loop consumed a temporary Vector (1.72×). Stopping after 1,024 matches took 1.645 µs compared with 607.920 µs. In this workload the first 1,024 elements all match. Sparse matches require a longer scan.

#### Choose a page at runtime in `foreach`

Put the page calculation in `slice()` to switch between a numbered page and the last few matches. The loop can start without building a Vector for each step.

```php
$v = std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
$page = 2;
$size = 2;
$fromEnd = false;
$sum = 0;
foreach ($v->filter(fn(int $n): bool => $n % 2 === 0)
           ->slice($fromEnd ? -$size : ($page - 1) * $size, $size)
           ->map(fn(int $n): int => $n * 10) as $i => $value) {
    $sum += $value;
    if ($i === 0) {
        break;
    }
}
echo $sum, "\n"; // 60
```

The even numbers are `2, 4, 6, 8, 10`. With two results per page, page 2 contains `6, 8`. Its first key is `0`, so the loop stops after adding `60`. Set `$fromEnd` to `true` to select `8, 10` and get `80`.

- TPC selects the source once and evaluates the bounds before the first iteration. Changing `$page` or `$size` inside the loop does not change the page. An empty page leaves the key and value variables untouched.
- A typed Boolean or an integer comparison can select between two integer expressions in either bound. The condition and both branches must be free of side effects. With a call such as `slice(nextOffset(), $size)`, TPC keeps the original evaluation order.
- The source can be a local container, a row of a fixed array, a Native class container property or a container returned by a function or method. For `$rows[$i++]`, the row is selected before a bound or callback reads `$i`. A temporary source stays alive through the loop.
- `break` and `return` stop forward iteration. A negative offset can require a separate scan to locate the page first. If the loop can modify the source through a call or alias, TPC computes the result before entering the loop.

In a local MSVC `/O2` benchmark with 262,144 `uint16` inputs and a conditional offset, processing a page of 1,024 even numbers took 6.550 µs instead of 781.600 µs. Stopping after 16 results took 3.143 µs instead of 673.293 µs. A plain integer offset already supported fusion.

#### Read Native object properties

Vector, one-dimensional Array, Map and OrderedMap can filter Native objects, read scalar properties and accumulate a result in one traversal. The Map ordering rules above still apply.

```php
#[Native]
class Sample {
    public uint8 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

function main(): void {
    $rows = std::vector<Sample>();
    $rows->push(new Sample(100));
    $rows->push(new Sample(200));
    $sum = $rows->filter(fn(Sample $r): bool => $r->id >= 100)
                ->map(fn(Sample $r): uint8 => $r->id * 10)
                ->reduce(fn(int $s, uint8 $n): int => $s + $n, 0);
    echo $sum; // 440
}
```

Both objects pass the filter. The `uint8` return type converts `1000` and `2000` to `232` and `208` before the `int` addition yields `440`. The pipeline builds neither a filtered object container nor a Vector of mapped values.

- Callbacks may read public, non-nullable scalar instance properties directly on a parameter, including fixed-width integers and `float32`. The property must have no getter hook. Capture a Native object by value to compare identity with `===` or `!==`.
- `filter()` and an identity map such as `map(fn(Sample $r): Sample => $r)` preserve the original object. The result container is independent. Changes to an object's properties remain visible through other references to it. Required null checks and GC roots remain in place.
- `count()` and `reduce()` with a scalar accumulator can fuse with the preceding stages. Indexed reads, `keyExists()` and `getOrDefault()` also support Native objects.
- Property writes, method calls, constructing or cloning objects, nested property reads and object accumulators preserve the corresponding stage boundaries.

#### When can a query skip the null checks?

In this example every element comes from `new Sample(...)`. TPC can stop at ID `10` without first scanning the other pointers. Use the `Sample` class above.

```php
$items = std::vector<Sample>();
for ($i = 0; $i < 200; ++$i) {
    $items->push(new Sample($i));
}
$hit = $items->filter(fn(Sample $r): bool => $r->id >= 10)->first();
echo $hit->id; // 10
```

- TPC tracks local Vector, one-dimensional Array, Map and OrderedMap instances created in the function body. An empty Vector has no null slots. A Vector created with a length and a fixed Array start with uninitialized slots. Use `fill(new Sample(0))` to share one object across all slots, or assign each constant index separately for distinct objects.
- The proof covers direct `new` and `clone` writes, including appends in a loop. In a fused pipeline it can remove both the preliminary scan for a short-circuit query or `foreach` and per-element argument checks in a full traversal.
- Container parameters and properties keep their checks. Passing a local container to another function, resizing it or writing a value that could be null ends the proof. A later null slot must still raise `Error` even when the first slot matches. An empty result still makes `first()` throw `UnderflowException`.

On Windows x64 with MSVC `/O2`, finding the first match near the start of a Vector of 131,072 objects took 0.200 µs with the proof and 83.963 µs with a preliminary scan. Counting all matches took 237.944 µs and 500.481 µs respectively. These are median times over 15 paired runs. Both versions used fusion. A late hit or miss still requires visiting most or all elements.

#### Fill a container from object variables

You can also create an object, set its fields and then append it. In this loop each iteration constructs a new `Sample` before `push()`. TPC can prove that every stored pointer is non-null.

```php
$ids = std::vector<int>([2, 8, 15]);
$items = std::vector<Sample>();
foreach ($ids as $id) {
    $item = new Sample(0);
    $item->id = $id;
    $items->push($item);
}
$hit = $items->filter(fn(Sample $r): bool => $r->id >= 8)->first();
echo $hit->id; // 8
```

- A local assigned with `new` or `clone` can supply a non-null value for `push()`, `insert()`, `fill()`, indexed writes and literal initializers. TPC also recognizes a simple assignment like `$copy = $item` at function scope. Changing a field preserves object identity. Reassigning `$item` later does not change a slot that already holds the original object.
- A non-nullable object parameter such as `Sample $seed` is checked on entry. An unchanged parameter can populate a local container with `$items->fill($seed)`. All those slots share one object. Receiving a container parameter gives no guarantee about its individual slots.
- Nullable parameters, unverified field values, a construction that only happens on some paths, or a possible reassignment to `null` in a loop keep the checks. TPC also stops relying on a variable after it may have escaped by reference.

With 131,072 objects on Windows x64 and MSVC `/O2`, finding an early match in a Vector populated through locals took 0.219 µs instead of 165.825 µs. Counting all matches took 279.350 µs instead of 600.913 µs. Times are medians of 15 paired runs. The gain depends on how early a query can stop.

#### Short-circuit queries on Native objects

Using the two `Sample` objects above, the filter keeps only the object with ID `200`. Its position changes from `1` to `0`, and its identity stays the same.

```php
$target = $rows[1];
$first = $rows->filter(fn(Sample $r): bool => $r->id > 100)->first();
$index = $rows->filter(fn(Sample $r): bool => $r->id > 100)->indexOf($target);
var_dump($first === $target, $index); // bool(true), int(0)
```

TPC can search the results of pure inline callbacks directly, without storing a filtered or mapped Vector. `first()` and `last()` return the original object when the result is an object. Both throw `UnderflowException` on an empty result. `isEmpty()` stops at the first match.

- `contains($target)` and `indexOf($target)` compare Native objects by identity. A different object with the same ID is a miss. The methods return `false` and `-1` respectively on a miss. For a scalar projection, each fixed-width integer conversion and `float32` rounding still happens before comparison.
- If slots may be null, TPC scans the pointers passed to the first Native callback before searching. A later uninitialized slot still raises `Error` on an early hit. Even `map(...)->isEmpty()` retains this check when the mapped values are unused. The scan is linear in the number of input slots. A leading `slice()` limits the scan to that range. Plain projections with no object callback add no such check.
- Use a local variable for the search value. If a function computes it or a callback modifies an object, TPC preserves the original evaluation order. For a hash Map, project `values()` before filtering to search in the current iteration order. An OrderedMap preserves key order.

On Windows x64 with MSVC `/O2`, filtering 131,072 Native objects and finding the 1,024th match by identity took 82.64 µs with fusion and 2,367.96 µs with a temporary Vector. When `indexOf()` found no match, the same measurements were 337.34 µs and 2,395.78 µs. Both fused times include the full pointer scan.

#### Look up a Native object by position or key

Use `[index]` when the entry must exist, `keyExists()` to test for a position or key, and `getOrDefault()` when a miss is expected. In the `Sample` example above, only the object with ID `200` passes the filter.

```php
$fallback = new Sample(0);
$row = $rows->filter(fn(Sample $r): bool => $r->id > 100)[0];
$exists = $rows->filter(fn(Sample $r): bool => $r->id > 100)->keyExists(1);
$other = $rows->filter(fn(Sample $r): bool => $r->id > 100)
              ->getOrDefault(1, $fallback);
var_dump($row === $rows[1], $exists, $other === $fallback);
```

This prints `true`, `false`, `true`. Position `0` refers to the original second object. There is no position `1` after filtering, so the last query returns the same `$fallback` object. Each query runs independently.

- On a Vector or a one-dimensional Array, a pure `map()` keeps positions. TPC can map just the requested element, or skip the mapping for `keyExists()`. A filter numbers its matches from zero. An invalid subscript raises `Error` with the number of matches, including for a negative index.
- Map and OrderedMap retain their keys. TPC can find the key and test that entry against the filter. A rejected entry counts as missing. After `keys()` or `values()`, subscripts refer to positions in iteration order.
- If slots may be null, TPC validates the first Native callback’s input before any early exit. This linear scan still runs on a miss or when a mapping is skipped. A leading `slice()` restricts the scan. Without an object callback, an existing null slot still counts as present and `getOrDefault()` returns `null` for it.
- The default must match the result type. A local Native object or `null` can be passed directly. A call such as `getOrDefault($i, makeFallback())` evaluates the default once even on a hit. TPC keeps the intermediate result when an argument can have side effects.

On Windows x64 with MSVC `/O2`, reading position `1023` after filtering 131,072 Native objects took 79.50 µs with fusion and 2,303.90 µs with a temporary Vector. A `getOrDefault()` miss just past the final match took 283.26 µs and 2,280.28 µs respectively, including the pointer checks.

#### Slice the matching Native objects

Start with the two `Sample` objects above (IDs `100` and `200`). To take the last two matches, place `slice(-2, 2)` after `filter()`.

```php
$rows->push(new Sample(50));
$rows->push(new Sample(150));
$offset = -2;
$page = $rows->filter(fn(Sample $r): bool => $r->id >= 100)
             ->slice($offset, 2);
var_dump($page[0] === $rows[1]); // bool(true)

$sum = $rows->filter(fn(Sample $r): bool => $r->id >= 100)
            ->slice($offset, 2)
            ->map(fn(Sample $r): uint8 => $r->id * 10)
            ->reduce(fn(int $s, uint8 $n): int => $s + $n, 0);
echo $sum; // 428
```

The filter keeps IDs `100`, `200` and `150`. The page contains `200` and `150` in that order. Its indices start at zero. The Vector owns its own slots and points to the original objects. The second query narrows `2000` and `1500` to `208` and `220` at the `uint8` return boundary, then adds them.

- With pure inline callbacks, TPC can write just the requested page into a result Vector. Chaining `count()`, a scalar `reduce()`, a query or an indexed read can also avoid creating the page. Each chain runs independently.
- Offsets and lengths can be typed local integers. A negative length drops matches from the end. A tail or a nested slice may require another pass to find the boundary. On a Map or OrderedMap, use `values()` to slice by iteration position. Hash Map order can change on rebuild.
- `slice(0, 2)->filter(...)` passes at most two objects to the filter. `filter(...)->slice(0, 2)` checks all pointers passed to the filter if any could be null, even if the page is empty. A later uninitialized slot still raises `Error`. This pointer scan is linear in the input size.
- If a callback writes a field or a function computes a bound, TPC preserves the original evaluation order. Fixed-width conversions and `float32` rounding still occur at each declared boundary.

On Windows x64 with MSVC `/O2`, filtering 131,072 Native objects and returning the last 1,024 matches took 176.46 µs with fusion and 2,536.40 µs with a temporary filtered Vector. Mapping those matches to `uint16` and summing them took 183.92 µs and 2,567.28 µs respectively. These times include the pointer checks.

#### Iterate over Native objects with `foreach`

With the same `$rows` as above, you can read a matching object directly. The loop keeps the original object, so `===` compares its identity even when several rows have the same `id`.

```php
$sum = 0;
foreach ($rows->filter(fn(Sample $r): bool => $r->id >= 100) as $i => $row) {
    $sum += $row->id;
    if ($i === 0) {
        break;
    }
}
echo $sum; // 100
```

TPC can feed each match directly to the loop without building a filtered Vector. An identity `map(fn(Sample $r): Sample => $r)` preserves the pointer. A scalar projection such as `map(fn(Sample $r): uint8 => $r->id * 10)` narrows each result before the loop sees it. For a hash Map, start with `values()` to use its current iteration order. An OrderedMap can keep its keys.

- If slots may be null, TPC checks the first Native callback’s input before assigning the first key or value. This extra pass reads pointers only. A later uninitialized slot still raises `Error` even with `break`, `return` or a zero-length slice after the callback.
- When a scan is needed, `slice(0, 1)->filter(...)` checks only the first slot. `filter(...)->slice(0, 1)` checks the whole input. A slice or projection alone adds no callback checks.
- Direct field reads follow the same rules as in the callback. If the body writes a property or calls a method, TPC first builds the result. If two slots point to the same object, changing the first occurrence cannot affect whether the second one was selected.

On Windows x64 with MSVC `/O2`, filtering 131,072 Native objects and summing the 65,536 matching IDs took 655.49 µs with fusion and 2,787.05 µs with a temporary Vector. Stopping after 1,024 matches took 86.02 µs and 2,315.46 µs respectively. Both fused cases include the full pointer check.

### When can local containers avoid a Box?

A local Array, Vector, Map or OrderedMap of integers, floats, booleans or strings can avoid a Box when the compiler can prove all uses need only the container itself. Typical operations include indexed reads and writes, `count()`, `push()`, `clear()`, iteration by value and returning a scalar element.

- A local initialized once at function scope that stays bound can use direct C++ storage. Fixed arrays still use heap storage. See the [benchmark for all four containers](../../benchmark/container-fusion/local-storage-workload.php).
- A local initialized in a branch or loop, reassigned with a matching constructor or released with `unset()` can use a local pointer. An unbound local allocates no container. The new value replaces the old one only after construction succeeds. The initializer can read the previous value, which remains available if construction fails. See the [loop benchmark](../../benchmark/container-fusion/local-binding-workload.php).

### When does conditional sharing register a Box?

The compiler can defer Zend resource registration when only a branch or loop body needs to share a container.

```php
function updateValue(std::vector<int> $items): void {
    $items[0] += 1;
}

function localValue(int $i, bool $share): int {
    $items = std::vector<int>();
    $items[] = $i;
    if ($share) {
        updateValue($items);
    }
    return $items[0];
}
```

`localValue(5, false)` returns 5 without registering a Zend resource. `localValue(5, true)` registers one when calling `updateValue()` and returns 6. Both paths allocate the C++ container and Box header on the heap. Registration transfers ownership at the same address without copying elements. See the [benchmark by sharing rate](../../benchmark/container-fusion/local-lazy-workload.php).

Eligible uses include passing a container to a known Std parameter, returning it with a declared Std return type, placing it in a PHP array literal, assigning it to a typed container property and sharing it via `toStd*()`. Multiple uses of a binding share one resource. Rebinding or calling `unset()` leaves existing aliases attached to the original container. If construction fails, the old binding retains any changes made to it during initialization.

The compiler checks every assignment and use of the variable. Unconditional sharing at function scope, closure capture, receiving a returned container or an existing Box, and unknown calling conventions retain ordinary boxing. For constructors that import data from variables, the compiler must know at the first binding that each source is a PHP array. A direct call to `get_resources()` keeps Boxes in that function, but other functions cannot rely on the resource table to enumerate all of their caller’s local containers.

### How do I clear a container?

```php
$scores = std::vector<int>([80, 95]);
$scores->clear();
$scores[] = 100;
echo $scores[0];  // 100
```

Clearing a Vector, Map or OrderedMap removes every entry. Other variables sharing the container see the change. A fixed Array keeps its dimensions and resets its elements to their initial values. Finish iterating a resizable container before clearing it.

For an unboxed local, `unset($scores)` frees the container storage immediately. For boxed locals and by-value parameters, it releases the local reference to the Box. Releasing the last reference destroys the container and frees its storage. Other owners of the same Box retain its contents. Repeated calls to `unset()` are safe.

```php
$scores = std::vector<int>([80, 95]);
$alias = $scores->toStdVector<int>();
unset($scores);
echo $alias[0];  // 80
unset($alias);  // Releases the last reference
$scores = std::vector<int>([100]);
```

After `unset()`, rebind the local with a matching constructor, return value or Box conversion. Arbitrary dynamic values cannot replace a binding. In a Vector or Array, `unset($scores[0])` resets that element and keeps the length unchanged.

Locals and parameters containing Native objects also support `unset()`. Other bindings remain valid. Releasing the last owner frees the container and its GC root. Existing binding restrictions on properties, List and Dict still apply.

### Can I read a container directly from a function call?

If `items()` returns a `std::vector<int>`, you can use `items()[0]`, `count(items())` or `foreach (items() as $item)`. Each expression calls the function once. Use `$items = items();` to reuse the result.

## std::array

`std::array` is a fixed-length array whose length and element type are determined at compile time.

```php
function main(): void
{
    $array = std::array<int, 100>();

    $array[0] = 123;
    $array[99] = 456;

    var_dump($array[0]);
}
```

Characteristics:

- fixed length
- supports bounds checking
- fixed element type
- supports nested structures
- suited for matrices, fixed-length buffers, and fixed-structure data

Nested example:

```php
function main(): void
{
    $matrix = std::array<int, [3, 4]>();

    $matrix[0][0] = 10;
    $matrix[2][3] = 99;

    var_dump($matrix[2][3]);
}
```

`std::array` supports copy of the same type:

```php
function main(): void
{
    $a = std::array<int, 3>();
    $b = std::array<int, [2, 3]>();

    $b[1][0] = 10;
    $b[1][1] = 20;
    $b[1][2] = 30;

    $a = $b[1]; // allowed, types are exactly identical, performs a std::array copy
}
```

## std::vector

`std::vector` is a dynamically-sized contiguous array.

```php
function main(): void
{
    $vector = std::vector<int>();

    $vector[] = 1;
    $vector[] = 2;
    $vector[] = 3;

    var_dump($vector[1]);
    var_dump(count($vector));
}
```

An initial length can also be specified:

```php
$vector = std::vector<float>(1024);
```

Characteristics:

- dynamic length
- contiguous memory
- suited for a large number of elements of the same type
- better access performance than PHP Array
- fixed element type

Vectors of the same type can be copied:

```php
$a = std::vector<int>();
$b = std::vector<int>();

$b[] = 10;
$b[] = 20;

$a = $b; // allowed, types are exactly identical, performs a container copy
```

### Modifying Elements in foreach

When iterating over `std::vector`, `std::map`, or `std::orderedMap`, you can update the values of existing elements, for example using `+=`:

```php
foreach ($vector as $index => $value) {
    $vector[$index] += 10;
}
```

During iteration you cannot perform structural modifications that may invalidate the C++ iterator, including appending elements, inserting or overwriting keys, `unset()`, and replacing the container as a whole. The compiler reports these directly as errors. When the structure needs to change, record the keys to be processed first and apply the modifications uniformly after the `foreach` ends.

## std::orderedMap

`std::orderedMap` is an ordered key-value container.

```php
function main(): void
{
    $map = std::orderedMap<string, int>();

    $map["a"] = 1;
    $map["b"] = 2;

    var_dump($map["a"]);
}
```

Characteristics:

- fixed key type
- fixed value type
- suited for scenarios requiring a stable key-value structure
- supports string keys and int keys

Example:

```php
$map = std::orderedMap<int, float>();

$map[10] = 1.25;
$map[20] = 3.5;
```

orderedMap containers of the same type can be copied:

```php
$a = std::orderedMap<int, int>();
$b = std::orderedMap<int, int>();

$b[10] = 100;
$a = $b;
```

## std::map

`std::map` is a hash-table key-value container.

```php
function main(): void
{
    $map = std::map<int, int>();

    $map[100] = 1;
    $map[200] = 2;

    var_dump($map[100]);
}
```

Characteristics:

- fixed key type
- fixed value type
- suited for a large number of key-value lookups
- usually used for mapping scenarios that do not require ordering

map of the same type can be copied:

```php
$a = std::map<int, int>();
$b = std::map<int, int>();

$b[1] = 42;
$a = $b;
```

## Supported Element Types

Built-in element types include `int`, `float`, `bool`, `string`, `array`, `object`, `any`, `stream`, `box`, `bigint`, `bigfloat` and `decimal`.

Class names can also be used as the value type:

```php
class User
{
}

$vector = std::vector<User>();
$array = std::array<User, 10>();
$map = std::orderedMap<string, User>();
```

Class-typed containers check the object type at write time to prevent mixing in incorrect objects.

## Fixed-width integers and float32

If sensor IDs range from 0 to 65535, you can store them as `uint16`. Use `float32` for temperatures when single precision is sufficient.

```php
#[Native]
class Reading
{
    public uint16 $sensor;
    public float32 $temperature;
}

function main(): void
{
    $r = new Reading();
    $r->sensor = 7;
    $r->temperature = 23.5;

    $latest = std::map<uint16, float32>();
    $latest[$r->sensor] = $r->temperature;
    $latest[8] = 21;
    var_dump($latest[7], $latest[8]);
}
```

This prints `float(23.5)` and `float(21)`. The first write uses the matching Native fields directly. The second converts the integer key `8` to `uint16` and the integer value `21` to `float32`.

| Type | Map and OrderedMap keys | Array, Vector, Map and OrderedMap values | PHP expression type |
| --- | --- | --- | --- |
| `int8`, `int16`, `int32` | Yes | Yes | `int` |
| `uint8`, `uint16`, `uint32`, `uint64` | Yes | Yes | `int` |
| `float32` | No | Yes | `float` |

These types are available only in the C++ containers above, in [direct inline algorithm callbacks](#explicit-widths) and on [Native properties](NATIVE_CLASS_OBJECT.md), including promoted constructor properties. They are invalid in `std::list`, `std::dict`, ordinary class properties, regular function and method parameters and returns, `std::func` signatures and `std::thread()` entry points. You can pass or return a whole container with an exact type match. For example, a function expecting `std::vector<int>` cannot accept `std::vector<uint8>`.

Writes check the PHP value type before converting to the destination storage type. A Native field can skip conversion only when its storage type matches exactly, including signedness. Lookups, updates and deletions use the same key conversion. When you pass an element to the Zend VM or convert a container to a PHP array, fixed-width integer keys and values become PHP `int` values and `float32` becomes PHP `float`.

Compound assignments on fixed-width integer elements follow the same rules as Native properties. The operation uses signed `int` arithmetic and converts the result back to the element type. For example, if the first element of a `std::vector<uint64>` holds `7`, `$values[0] %= -3` stores `1`.

> **You are responsible for range, signedness and precision.** Assignments, copies and array imports do not check for lossless conversion. Integers can overflow, lose high bits or change sign. Reading a `uint64` above `PHP_INT_MAX` can produce a negative number. A `float32` can overflow or lose precision. For example, `16777217.0` can round to `16777216.0`. Converting back to `float` cannot recover the lost precision.
>
> Distinct keys can also become equal after conversion. In `std::map<uint8, int>`, both `1` and `257` become key `1`, so the later write overwrites the previous value.

## Conversion with PHP Array

**Whole containers have object semantics for assignment and parameter passing.** For Vector, Array, Map and OrderedMap, `$b = $a` makes both variables refer to the same container. Both see element updates, appends and calls to `clear()`. Reassigning or unsetting one variable only changes its own binding. Existing container bindings must match the kind, key and value types, storage widths and all dimensions.

```php
function update(std::vector<int> $v): void
{
    $v[0] = 7;                    // Visible to the caller
    $v = std::vector<int>([99]);  // Rebinds only the parameter
}

function main(): void
{
    $a = std::vector<int>([1, 2]);
    $b = $a;
    update($b);
    var_dump($a === $b, $a[0]);  // true, 7
    $copy = $a->copy();         // Independent typed container
    $array = (array) $a;        // Ordinary PHP array
}
```

**Multidimensional fixed arrays store rows inside the parent array.** Assigning a row to a local, passing it to a matching Std parameter or returning it with a Std return type copies the row into a new container with the remaining dimensions. Object elements retain their identity. Writing directly to `$matrix[2][0]` updates the parent.

```php
$matrix = std::array<int, [4, 8]>();
$matrix[2][0] = 5;
$row = $matrix[2];              // Independent std::array<int, 8>
$alias = $row;                  // Shares the row copy
$alias[0] = 9;
var_dump($matrix[2][0], $row[0]); // 5, 9
$matrix[2] = $row;              // Copies eight elements back
```

When migrating existing code, use `(array) $a` to convert an ordinary container to a PHP array and `$a->copy()` to create a separate container of the same type. Containers of Native objects cannot convert to PHP arrays. List and Dict retain PHP array copy-on-write behavior.

## Parameters and returns

Use the full generic type for parameters and returns. Ordinary Std Containers **pass and return the Box by value and share the underlying C++ container**. The caller sees changes made by the callee. When a function returns its parameter, the original variable and the result still share the contents. See [how updates work in both directions](TYPE_ANNOTATIONS.md#parameters-and-returns).

Inherited read-write properties must keep their full generic type. A child cannot change a parent’s `std::list<int>` property to `std::list<string>`. TypePHP also rejects a child property with the same name as a private property in the parent.

Here, `values()` creates a new container. The caller retains the returned Box and calls `update()` to modify that same container.

```php
function update(std::vector<int> $vector): void
{
    $vector[0] = 100;
}

function values(): std::vector<int>
{
    return std::vector<int>([1, 2]);
}

function main(): void
{
    $vector = values();
    update($vector);
    var_dump($vector[0]); // int(100)
}
```

For an existing Box use `$vector = $boxes['items']->toStdVector<int>();`. The compiler rejects known type mismatches. A mismatch in a dynamic Box throws `TypeError` at runtime. Containers holding Native Objects pass by C++ reference and cannot be recovered from a Box or returned by value. See [storage and passing rules](TYPE_ANNOTATIONS.md).

Use a generic constructor to create an independent container from a PHP array or Box. `std::vector<int>($data)` requires a PHP array satisfying `array_is_list()`. `std::vector<int>($box)` checks and copies a vector. See [runtime initialization](STD_CONTAINER_INITIALIZATION.md) for all four container kinds.

## A Brief Introduction to the Compilation Principle

An ordinary PHP Array is usually represented as a dynamic structure during AOT compilation:

```cpp
php::Array
php::Var
```

This means every access needs to preserve PHP's dynamic semantics.

std containers are different. The compiler records container metadata while parsing the code:

- container type
- element type
- key type
- class type
- dimension information of `std::array`
- type ID

For example:

```php
$vector = std::vector<int>();
```

can generate something like:

```cpp
php::StdVector<php::Int> vector;
```

For another example:

```php
$array = std::array<int, [2, 3]>();
```

can generate something like:

```cpp
php::StdArray<php::StdArray<php::Int, 3>, 2> array;
```

Therefore the compiler can directly generate strongly-typed access code:

```php
$array[1][2] = 100;
```

which corresponds approximately to:

```cpp
array[safeIndex(1, 2)][safeIndex(2, 3)] = 100;
```

This brings several benefits:

- type conversion is determined at compile time
- shorter container access paths
- more compact element layout
- the C++ compiler can further optimize
- errors surface earlier at compile time
- friendlier to performance-sensitive code

## Usage Recommendations

Scenarios suitable for std containers:

- large-scale numeric computation
- fixed-structure data
- a large number of elements of the same type
- array access in high-frequency loops
- mapping tables with stable key/value types
- hot paths that need to reduce the dynamic overhead of PHP Array

Scenarios not suitable for std containers:

- highly dynamic data structures
- frequently changing key/value types
- requiring full compatibility with PHP Array behavior
- flexible object structures at the business layer
- data from external input with an unstable structure

The recommended approach is: keep using PHP Array or objects at the business boundary, and use std containers inside performance hot spots.

## Performance Tests
### PHP Array
Test code:
```php
$u = (int)$argv[1];
echo "u: $u\n";
$r = rand(0, 10000);
$a = array_fill(0, 10000, 0);

$begin = microtime(true);
for ($i = 0; $i < 10000; $i++) {
    for ($j = 0; $j < 100000; $j++) {
        $a[$i] += $j % $u;
    }
    $a[$i] += $r;
}

echo $a[$r] . "\n";
$end = microtime(true);
echo "sec: " . ($end - $begin) . "\n";
```
Test result:
```bash
php examples/array-loop/jit.php 999999
u: 999999
4999953010
sec: 67.638107061386108
```

### std::array
Test code:
```php
function main(int $argc, array $argv): void
{
    $u = (int)$argv[2];
    echo "u: $u\n";
    $r = rand(0, 10000);
    $a = std::array<int, 10000>();

    $begin = microtime(true);
    for ($i = 0; $i < 10000; $i++) {
        for ($j = 0; $j < 100000; $j++) {
            $a[$i] += $j % $u;
        }
        $a[$i] += $r;
    }

    echo $a[$r] . "\n";
    $end = microtime(true);
    echo "sec: " . ($end - $begin) . "\n";
}
```

Test result:
```shell
./main examples/array-loop/main.php 999999
u: 999999
4999950397
sec: 6.3918659687042236
```

### C++ Test
Test code:
```cpp
#include <iostream>
#include <vector>
#include <cstdlib>
#include <ctime>
#include <chrono>

int main(int argc, char* argv[]) {
    std::srand(static_cast<unsigned>(std::time(nullptr)));

    long u = std::stoi(argv[1]);
    std::cout << "u: " << u << "\n";

    long r = std::rand() % 10001;
    std::vector<long> a(10000, 0);

    auto begin = std::chrono::high_resolution_clock::now();

    for (int i = 0; i < 10000; i++) {
        for (int j = 0; j < 100000; j++) {
            a[i] += j % u;
        }
        a[i] += r;
    }

    std::cout << a[r] << "\n";

    auto end = std::chrono::high_resolution_clock::now();
    std::chrono::duration<double> diff = end - begin;
    std::cout << "sec: " << diff.count() << "\n";

    return 0;
}
```
Test result
```bash
g++ examples/array-loop/loop.cc -o loop -O3
./loop 999999
u: 999999
4999954742
sec: 6.22351
swoole@swoole-26:~/workspace/aot/compiler$ 
```

### Conclusion
The `std::array` container provided by the `AOT` compiler is almost `10` times as fast as `PHP Array`, and its performance is completely consistent with C++'s `std::vector`.

## Summary

PHP Array is a general, flexible, and highly expressive data structure, but its dynamism brings costs in type specification and performance.

Swoole AOT's std containers provide a path better suited for compiler optimization:

- use `std::array` to express fixed-length strongly-typed arrays
- use `std::vector` to express dynamic contiguous strongly-typed arrays
- use `std::orderedMap` / `std::map` to express strongly-typed mappings
- an ordinary variable receiving a std container is automatically converted to a PHP Array
- std containers of the same type support native copy
- Generic parameters pass container references between functions

They let PHP code maintain high readability while providing the AOT compiler with sufficiently clear type information, thereby achieving more stable and more predictable performance.
