# Built-in generics

Use generics in TypePHP AOT source files. PHP files read directly by ZendVM or OPcache must use PHP syntax. Type arguments are mandatory. The name must touch `<`. Spaces inside the angle brackets are fine.

[C++ Std containers](STD_CONTAINERS.md) support fixed-width storage. For example, `std::map<uint16, float32>` stores unsigned 16-bit keys and single-precision values. Only values can use `float32`. Neither `std::list` nor `std::dict` supports fixed-width types. Parameter and return types must match the complete container type. You are responsible for range, signedness and precision when converting numbers.

```php
function identity(std::vector<int> $items): std::vector<int> {
    return $items;
}

function main(): void {
    $v = std::vector<int>([10]);
    $shared = identity($v);
    $copy = std::vector<int>($v);
    $array = (array) $v;
    $shared[] = 20;
    var_dump(count($v), count($copy), count($array)); // 2, 1, 1
}
```

## Where each type can be used

Properties include instance and static fields. Parameters and results refer to statically resolved calls to named functions and methods. See the [glossary](GLOSSARY.md) for storage terminology.

| Type | Local and parameter storage | Return | Zend property | Native property | Recovery |
| --- | --- | --- | --- | --- | --- |
| Ordinary Array, Vector, Map, OrderedMap | Share the Box across calls | Shared Box | Box | Direct C++ field | Matching Box conversion |
| The same containers holding Native objects | Rooted locals and borrowed C++ parameters | By value in Native functions and methods | Forbidden | Direct C++ field | Forbidden |
| List, Dict | Zend Array, copy-on-write or explicit `&` | Copy-on-write | Zend Array | Zend Array | Check keys and values |
| Func with PHP values and Zend classes | Keep the signature | Same signature | Closure | Closure | `toStdFunc` |
| Func with a Native parameter or result | AOT only | Same signature | Forbidden | Native callable field | Forbidden |

Zend and Native classes initialize container properties automatically. Each new object gets its own containers. Static properties are shared within the request. Vector, Map, OrderedMap, List and Dict start with zero elements. Array keeps its declared size. For example, `std::array<int, 3>` starts with three elements.

An empty container is ready to use, so `isset()` returns `true`. Use `empty()` or `count()` to check whether it has any elements.

A Native Container holds Native objects. A Native class can also own ordinary containers and Zend objects. A List or Dict always uses Zend Array storage. A `#[Native]` function or Native Class method can [return a container by value](NATIVE_CLASS_OBJECT.md#92-returning-containers-by-value). The caller owns a separate container and GC root. Its elements point to the original objects. A callback naming a Native class can be returned through a matching signature. It may only capture ordinary PHP values by value.

## Construction and conversion

- `std::array<int, [3, 4]>()` declares three rows and four columns. Lengths are nonnegative integer literals. `16` and `[16]` give the same shape. Multi-dimensional arrays use one list of dimensions.
- `std::vector<float>(1024)` sets the initial length. Arrays and vectors require consecutive input keys in order, starting at zero. Fixed arrays check the length of every dimension.
- `std::map<string, int>()` and `std::orderedMap<int, string>()` require integer or string keys. Runtime input retains its actual PHP keys. An empty PHP array satisfies `array_is_list()` and works only with integer-key maps. An explicit empty initializer such as `std::map<string, int>([])` constructs an empty map.
- `std::list<int>()` permits sparse integer keys and append. `std::dict<string, int>()` requires explicit keys. Both support `clear()`. Converting a plain PHP array copies referenced elements by value and preserves object identity.
- The four C++ container constructors copy a matching Box. A matching `toStdVector<int>()` or other Box conversion shares storage. Assigning a whole Vector shares its storage. Use `(array) $v` for a PHP array. Receiving a typed function result preserves the Box.
- A local can receive an ordinary boxed container result in a branch or loop and later bind to another result of the same type. See [binding and uninitialized access](TYPE_ANNOTATIONS.md).
- `toStdList` and `toStdDict` apply the same validation as their constructors on existing values. All generic conversion methods use empty parentheses after the type arguments.

See [storage and identity](TYPE_ANNOTATIONS.md), [runtime construction](STD_CONTAINER_INITIALIZATION.md), [container operations](STD_CONTAINERS.md) and [typed PHP arrays](TYPED_ARRAYS.md).

## Static contracts and dynamic checks

Match container kind, keys, elements, class names and dimensions. Resolve imports before comparing classes. A subclass instance can be an element of a container of its base class. Passing a container of the subclass as a mutable container of the base class would allow incompatible writes and is forbidden.

Declare `std::func<(User, int &): User>` on a parameter, result or property. Initialize it with an anonymous function, arrow function or matching callback. Parameter order, types, reference markers and result must match. Calling the callback accepts subclass instances. A callback naming a Native class cannot appear in a Zend class method signature or pass through `mixed`, PHP arrays or `toStdFunc`. See [callback design](STD_FUNC_DESIGN.md).

Known declaration and call mismatches are compile-time errors. At dynamic boundaries a wrong Box, element type or callback signature throws `TypeError`. A wrong input shape for an Array or Vector throws `ValueError`. Following [PHP strict typing](https://www.php.net/manual/en/language.types.declarations.php#language.types.declarations.strict), an integer element can widen to `float`. Other scalar conversions require an explicit cast. Keys must match exactly. An entire `std::vector<int>` cannot substitute for a `std::vector<float>`. Indexed operations on a named Zend property or a returned boxed container evaluate the receiver once and retain its Box for the operation. See the [boundary audit](../zh-cn/GENERIC_AUDIT.md).

## Syntax limits

Container constructors accept at most one positional initializer. Named arguments and argument unpacking are invalid. Use `any` (or `var`) for dynamic container elements and `mixed` in callback signatures. Call conversion methods with `->` and no arguments. Static and nullsafe calls are unsupported.

Generic arguments cannot contain another generic type. To store callbacks of a single signature in a map, declare the signature on a handler property and store handlers. Ordinary `Closure` elements retain no static signature. User-defined generics are unsupported.

Only adjacent built-in names in valid positions take precedence over comparison operators. In `f(std::map<A,B>($x))` the parser sees one generic argument to `f`. In `f(std::map < A, B > ($x))` it sees two comparisons. Parentheses can make comparison intent explicit. See [compatibility](INCOMPATIBLE_PHP_FEATURES.md).
