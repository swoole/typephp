# AOT compile-time functions and keyword methods

This document records the compile-time functions, keyword methods, and related construction entry points that are specific to the AOT compiler. They are not part of standard PHP syntax, and an ordinary PHP runtime can only rely on the compatibility stubs provided by `src/polyfills.php`.

## Global function names

TypePHP reserves no global function names for compiler directives. Three global names have separate roles.

- `std::*` provides built-in functions. `std::readBuffer($str)` returns a `ReadBuffer` and `std::writeBuffer(int $capacity = 0)` returns a `WriteBuffer` with the requested capacity in bytes.
- `Type::*` is used only in compile-time attributes such as `#[MethodsFor(Type::Int)]`.
- `Bin::*` selects width, signedness and byte order in direct numeric buffer calls such as
  `$r->readInt(Bin::UInt32BE)`. The compiler selects C++ templates for fixed widths and direct codec calls for `Bin::VarInt` and `Bin::UVarInt`.
  There is no runtime class or enum for `Bin`. Type hints, reflection, variables and dynamic calls cannot carry a format.

The global `ReadBuffer` and `WriteBuffer` classes require Zend. Their numeric codecs are compiler intrinsics.
Use a namespace and explicit imports for conflicting application names.

Object type assertions use `std::object()` or the equivalent
`toObject()` keyword method.

`std`, `Type`, `Bin` and method names are case-insensitive. Type and format constant names are case-sensitive.

## Keyword methods

The table lists keyword methods without type arguments. See [built-in generics](GENERICS.md) for six container conversions and one callback conversion.

| Name | Equivalent behavior | Description |
| --- | --- | --- |
| `toAny()` | `std::any($receiver)` | Returns the receiver itself, but with the type degraded to `mixed/any`. |
| `toRef()` | `std::ref($receiver)` | Returns a reference to the receiver; parameter restrictions are the same as `std::ref()`. |
| `toObject()` | `php::toObject($receiver)` | May take a target-class parameter, performing object conversion/checking. |
| `instanceOf($class)` | `$receiver instanceof $class` | Returns bool; available to typed objects, ordinary objects, and objects held in mixed values. |
| `toInt()` | `php::toInt($receiver)` | Converts to a native int expression. |
| `toFloat()` | `php::toFloat($receiver)` | Converts to a native float expression. |
| `toString()` | `php::toString($receiver)` | Converts to a string expression. |
| `toBool()` | `php::toBool($receiver)` | Converts to a bool expression. |
| `toArray()` | `php::toArray($receiver)` | Converts to an array expression. |
| `toStream()` | `php::toStream($receiver)` | Converts to a stream expression. |
| `toBigInt()` | `php::BigInt::newInstance($receiver)` | Constructs a BigInt. |
| `toBigFloat()` | `php::BigFloat::newInstance($receiver)` | Constructs a BigFloat. |
| `toDecimal()` | `php::Decimal::newInstance($receiver)` | Constructs a Decimal. |

Constraints:

- `toAny()` and `toRef()` accept no parameters.
- `toRef()` only applies to receivers that can take references.
- A class can implement `toInt`, `toFloat`, `toString`, `toBool` or `toArray`. A public, non-static, zero-argument implementation with the exact return type takes precedence over the default conversion. Extensions cannot override built-in keyword methods.

`instanceOf()` accepts one class-name argument: a string, a dynamic class-name
expression, or `ClassName::class`. The named argument `class:` is supported.
Its name is case-insensitive and reserved in user classes, interfaces, and
traits; it cannot be exported as a first-class callable. It reuses the
`instanceof` operator lowering without calling an object method or `__call()`.

```php
$typed->instanceOf(User::class);
$object->instanceOf($className);
$nullable->instanceOf(User::class);  // false when the receiver is null
$nullable?->instanceOf(User::class); // null when the receiver is null; arguments are skipped

if ($value->instanceOf(User::class)) {
    // Known class literals retain instanceof's positive-branch type narrowing.
    $value->method();
}
```

The receiver and class-name expression are each evaluated once, from left to
right. Native Classes retain the existing static-resolution restrictions of
`instanceof`; `ClassName::class` allows compile-time type checks without passing
Native pointers to Zend.

## `std::` compile-time entry points

The following table lists commonly used `std::` compile-time functions.

| Name | Purpose | Main limitation |
| --- | --- | --- |
| `std::int($value)` | Explicitly creates a native int expression. | Requires 1 value parameter. |
| `std::float($value)` | Explicitly creates a native float expression. | Requires 1 value parameter. |
| `std::bool($value)` | Explicitly creates a native bool expression. | Requires 1 value parameter. |
| `std::bigInt($value)` | Constructs a BigInt. | Implicit construction from a float variable is not allowed. |
| `std::decimal($value)` | Constructs a Decimal. | A float variable must be converted via string or integer; float literals are handled per the original literal. |
| `std::bigFloat($value)` | Constructs a BigFloat. | Requires 1 value parameter. |
| `std::any([$value])` | Degrades the expression to `mixed/any`; when omitted, the value defaults to `null`. | Native objects and native-object std containers cannot escape through it. |
| `std::object($value, ClassName::class)` | Checks an object and restores its concrete class information. | Requires exactly 2 non-unpacked arguments and a compile-time-resolvable class name. |
| `std::ref($target)` | Explicitly passes a target by reference. | Only accepts variables, array elements, or object properties and is only valid as a call argument wrapper. |
| `std::expected($condition)` | Marks a condition as usually true. | Accepts exactly one non-unpacked argument and returns bool. |
| `std::unexpected($condition)` | Marks a condition as usually false. | Accepts exactly one non-unpacked argument and returns bool. |

## Generic containers

TypePHP AOT files require explicit type arguments. PHP itself cannot parse this syntax. Initializer entries are checked against the declared types. Parameters, properties and return types use the same [generic types](TYPE_ANNOTATIONS.md) without the final constructor parentheses.

| Construction | Purpose |
| --- | --- |
| `std::array<int, [3, 4]>()` | Create a fixed array with three rows and four columns. |
| `std::vector<float>(1024)` | Create a vector with 1024 elements. Omit the length to start empty. |
| `std::map<string, int>()` | Create a hash map. |
| `std::orderedMap<int, string>()` | Create a map ordered by key. |
| `std::list<int>($raw)` | Convert a value to an integer-keyed PHP array that permits append. |
| `std::dict<string, int>($raw)` | Convert a value to a PHP dictionary that requires explicit keys. |

Maps and dictionaries accept `int` or `string` keys. Empty parentheses create an empty list or dictionary. See [Typed PHP arrays](TYPED_ARRAYS.md).

## Std container conversion keyword methods

All six methods put types in `<>` and take no runtime arguments. Use class names directly, as in `toStdList<User>()`. For multiple dimensions, write `toStdArray<int, [3, 4]>()`.

| Name | Purpose | Main limitation |
| --- | --- | --- |
| `toStdArray<int, 3>()` | Recover a container from a Box. | Assign to a new local at function top level. |
| `toStdVector<int>()` | Recover a container from a Box. | Assign to a new local at function top level. |
| `toStdMap<string, int>()` | Recover a container from a Box. | Assign to a new local at function top level. |
| `toStdOrderedMap<int, string>()` | Recover a container from a Box. | Assign to a new local at function top level. |
| `toStdList<V>()` | Converts to an integer-key typed PHP array. | An identical contract copies directly; other sources receive strict key and value checks. |
| `toStdDict<K, V>()` | Converts to a typed PHP dictionary. | Keys must be `int` or `string`; other rules match `toStdList<T>()`. |

The first four methods check the existing Box against the requested kind, element types and dimensions. A mismatch throws `TypeError`. For example, `$items = $boxes['items']->toStdVector<int>();` retains the Box even if the array entry is replaced. The last two methods share the conversion rules of generic lists and dictionaries.

The seventh generic conversion, `$fn = $value->toStdFunc<(User): int>();`, checks an anonymous closure and keeps its captures. A mismatched signature throws `TypeError`. Signatures containing Native classes cannot be recovered from dynamic values. See [callback design](STD_FUNC_DESIGN.md).

## Mechanisms not counted in this list

- `$array->any()` is a universal method that maps to PHP `array_any()`, not the `std::any()` compile-time function.
- `Type::*` are compile-time type-description constants, not functions.
- keyword extension methods are a user-defined extension method mechanism and are not part of the fixed built-in compile-time function list.

## Implementation constraints

Compile-time functions should be usable in any legal expression position and maintain consistent semantics across all paths:

- `std::any()` is handled through one lowering entry; assignments, parameters, return values, array elements, and operator subexpressions share the same semantics.
- `std::ref()` / `toRef()` share one reference-wrapper recognizer across argument parsing, SSA, and optimizer paths.
- `std::object($value, ClassName::class)` replaces the removed global `objval()` helper. It is equivalent to `$value->toObject(ClassName::class)`, while allowing ordinary PHP projects to provide a compatible `std::object()` polyfill.
- `std::expected()` / `std::unexpected()` generate `EXPECTED(...)` / `UNEXPECTED(...)` respectively and produce no PHP runtime function call.

Future refactoring goals:

- Establish a unified `CompileTimeFunctionResolver` or equivalent module.
- Reuse the same compile-time function metadata in `parseExpr()` / `detectTypeOfExpr()` / `detectClassOfExpr()` / argument parsing paths.
- Continue unifying reference-wrapper behavior across different expression paths.
