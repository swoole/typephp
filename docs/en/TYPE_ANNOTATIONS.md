# Generic container types and storage

TypePHP AOT source files construct containers with `std::name<type arguments>(...)`. Use the same generic type without parentheses for parameters and return types of named functions and methods, and for properties. Type arguments are explicit. Class names follow namespace and `use` alias resolution.

| Type | Storage | Access |
| --- | --- | --- |
| `std::array<T, N>` | Fixed C++ array | Bounds checked per dimension, no append |
| `std::vector<T>` | C++ vector | Contiguous integer indices, `[]` append |
| `std::map<K, V>` | C++ hash map | Key lookup |
| `std::orderedMap<K, V>` | Ordered C++ map | Sorted by key |
| `std::list<T>` | Zend Array | Sparse integer keys and append |
| `std::dict<K, V>` | Zend Array | Explicit keys required |

Maps and dictionaries accept `int` or `string` keys. Only fixed arrays support multiple dimensions. `std::array<int, [3, 4]>` has three rows and four columns. Its last element is `$matrix[2][3]`. A single length of `16` is equivalent to `[16]`. Dimensions must be non-negative integer literals and dimension lists must be nonempty. The compiler checks element count and byte size for overflow and matches the full shape across calls.

## Parameters and returns

Ordinary [Std Containers](STD_CONTAINERS.md) **pass and return the Box by value and share the underlying C++ container**. Both the caller and the callee can modify the same elements without PHP's `&`. When a function returns its parameter, the variable receiving the result shares that container too. Writes do not trigger copy-on-write.

```php
function update(std::vector<int> $v): std::vector<int>
{
    $v[] = 20;
    return $v;
}

function main(): void
{
    $a = std::vector<int>([10]);
    $b = update($a);
    var_dump($a[1]); // int(20)

    $b[] = 30;
    var_dump($a[2]); // int(30)

    $a[0] = 40;
    var_dump($b[0]); // int(40)
}
```

If `foo()` declares a `std::vector<int>` return type, `$a = foo();` retains the Box returned by that call. So does `$v = foo()->toStdVector<int>();`. The recovery method is optional when the return type is known. Using `$copy = std::vector<int>(foo());` [constructs an independent copy](STD_CONTAINER_INITIALIZATION.md). If `foo()` creates a new container each time, separate calls produce independent containers. To copy the vector you already received, use `$copy = std::vector<int>($a);`.

Ordinary Std Container parameters exclude `&`, defaults, variadics and property promotion. Functions with generic return types require direct AOT calls. All normal paths must return an exactly matching value. Both parameter binding and result binding check the Box type and recover a C++ reference.

In a branch, loop or `try` block you can construct an ordinary Array, Vector, Map or OrderedMap, receive a function result or recover a Box with `toStd*()`. Use a separate assignment to bind a local. Subsequent bindings must match the element type, key type and fixed array dimensions. You cannot rebind or unset a local while iterating over it.

```php
function first(bool $load): int {
    if ($load) {
        $v = foo(); // foo() returns std::vector<int>
    }
    return empty($v) ? 0 : $v[0];
}
```

Before the assignment runs, `isset($v)` is `false` and `empty($v)` is `true`. Reading, writing, counting, iterating, passing or returning the unbound container throws an `Error`. A bound empty vector satisfies `isset($v)`. `unset($v)` restores the unbound state. These rules also apply to local containers of Native objects.

You can also index, count, iterate over, pass or return a `toStd*()` result directly, as in `count($box->toStdVector<int>())`. A failed runtime type check throws `TypeError` and preserves the previous binding.

Fixed arrays and vectors have no holes. Unsetting an element resets its value. Writing `$v[count($v)] = $x` is out of bounds. Append with `$v[] = $x`.

A [Native Container](GLOSSARY.md) holds Native Objects and passes directly by C++ reference. Locals and static Native Class properties register roots. Instance containers are traced through their owners. Native functions and native class methods can return containers by value. The caller owns a separate GC root. Containers cannot escape through a Box, Zend Array or dynamic call. See [Native Classes](NATIVE_CLASS_OBJECT.md) for request cleanup.

### Local assignments

`$a = $v;` shares a whole container. Assigning to an existing local of the same type changes only its binding. Use `$v->copy()` for a separate container and `(array) $v` for a PHP array. For a multidimensional Array, `$row = $grid[0];` creates a new container with the remaining dimensions. See the [assignment examples](STD_CONTAINERS.md).

### Property ownership

A Zend property holding an ordinary Std Container stores a Box. Use `$items = $obj->items->toStdVector<int>();` to keep that vector alive across reads and writes. Native classes hold C++ containers directly. Modify their elements without replacing the field. Request shutdown clears static fields.

## Existing values and dynamic access

[Typed PHP arrays](TYPED_ARRAYS.md) retain copy-on-write and allow reference parameters with identical contracts. Local assignment propagates the contract. An ordinary array or a copy of a dynamic property requires explicit validation. `std::list<int>($raw)` and `std::dict<string, int>($raw)` can also be passed by value or returned directly with matching types.

Use `$items = $boxes['items']->toStdVector<int>();` to recover an existing Box from an array. The local retains the original Box. All six [conversion keyword methods](COMPILE_TIME_FUNCTIONS.md#std-container-conversion-keyword-methods) use generic type arguments followed by empty parentheses.

## Metadata

Declaration caches and library stubs preserve the container kind, key and value types, resolved class names and all dimensions. A declaration change invalidates dependent callers. Library stubs use PHP-compatible internal metadata for reimport. Files read directly by ZendVM or OPcache must still use PHP syntax. For callback parameters, see [Strongly typed functions and closures](STD_FUNC_DESIGN.md).
