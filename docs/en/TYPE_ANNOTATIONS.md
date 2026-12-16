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

```php
function append_id(std::vector<int> $ids): void
{
    $ids[] = 7;
}

function names(): std::vector<string>
{
    return std::vector<string>(['Alice', 'Bob']);
}

function main(): void
{
    $ids = std::vector<int>();
    append_id($ids);
    $users = names();
    var_dump($ids[0], $users[1]); // 7, "Bob"
}
```

A PHPX Box owns an ordinary [Std Container](STD_CONTAINERS.md). Parameter binding checks its type and recovers a C++ reference. Changes to the elements are visible to the caller. These parameters exclude `&`, defaults, variadics and property promotion. Fixed arrays and vectors have no holes. Unsetting an element resets its value. Writing `$v[count($v)] = $x` is out of bounds. Append with `$v[] = $x`.

Functions with generic return types require direct AOT calls. All normal paths must return an exactly matching value. Receive a C++ container in a separate assignment to a new local at function top level. The local retains the returned Box and reuses its checked reference.

A [Native Container](GLOSSARY.md) holds Native Objects and passes directly by C++ reference. A local or a request-scoped Native Class static property owns its GC root. It cannot escape through a Box, Zend Array, dynamic call or return value. See [Native Classes](NATIVE_CLASS_OBJECT.md) for request cleanup.

## Existing values and dynamic access

[Typed PHP arrays](TYPED_ARRAYS.md) retain copy-on-write and allow reference parameters with identical contracts. Local assignment propagates the contract. An ordinary array or a copy of a dynamic property requires explicit validation. `std::list<int>($raw)` and `std::dict<string, int>($raw)` can also be passed by value or returned directly with matching types.

Use `$items = $boxes['items']->toStdVector(Type::Int);` to recover an existing Box from an array. The local retains the original Box. All six [conversion keyword methods](COMPILE_TIME_FUNCTIONS.md#std-container-conversion-keyword-methods) keep their original argument syntax.

## Metadata

Declaration caches and library stubs preserve the container kind, key and value types, resolved class names and all dimensions. A declaration change invalidates dependent callers. Library stubs use PHP-compatible internal metadata for reimport. Files read directly by ZendVM or OPcache must still use PHP syntax. For callback parameters, see [Generic callback signatures](STD_FUNC_DESIGN.md).
