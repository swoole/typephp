# Strongly typed functions and closures

`std::func<(string): int>` describes a function that takes one string and returns an integer. The compiler checks assignments, arguments, return values and calls against this signature. Usually only function and method interfaces need an explicit signature.

## Use a closure

```php
function measure(std::func<(string): int> $fn, string $text): int
{
    return $fn($text);
}

function makeMeasure(): std::func<(string): int>
{
    return fn(string $s) => strlen($s);
}

function main(): void
{
    $length = makeMeasure();
    echo measure($length, 'abc');              // 3
    echo measure(fn($s) => strlen($s), 'abcd'); // 4
}
```

Use an arrow function or an anonymous function to create a strongly typed function. You can assign, pass or return an existing value with the same signature. Use `()` for zero parameters and `void` for no result, as in `std::func<(): void>`.

`std::func` names a type and has no constructor. Function names in strings, callable arrays, invokable objects and first-class named callables such as `strlen(...)` cannot initialize it. To call a named function, spell out the interface with an arrow function such as `fn(string $s) => strlen($s)`.

## Infer a signature

```php
$log = function (int $id, string $name) {}; // (int, string): void
$size = fn(string $s) => strlen($s);        // (string): int
$identity = fn($x) => $x;                  // Ordinary dynamic Closure
```

1. **Parameters** use explicit declarations first. A known target signature supplies omitted parameter types. In the call to `measure` above, the compiler checks the closure body with `$s` typed as `string`. The parameter count and `&` markers must match. If a parameter lacks both a type and a target signature, the closure stays dynamic. Later calls do not determine its type.
2. **Results** use the explicit return declaration when present. The compiler checks the body against it. Without a declaration, infer `void` when all normal exits return no value, including an empty body or a bare `return;`. If all normal exits return the same known type, infer that type. Paths that throw do not contribute a result. If all paths throw, inference cannot determine a result type.
3. **Ambiguous results** require an explicit return type in a strongly typed context. Declare `mixed` to permit different result types. If some paths omit a required result, add the missing returns. An unknown signature never defaults to `mixed` or `void`.

For signatures without Native classes, when selecting a callback with `if`, a ternary or `match`, matching branches preserve the signature, including reference parameters. Conflicting known signatures are compile errors. Without an expected signature, an unknown branch leaves the result dynamic. When all assignments are closures with the same arity and reference positions, positional calls can still write back reference arguments. Use a check such as `$fn->toStdFunc<(int &): void>()` to recover a typed callback.

A known signature does not guarantee that a callback has been assigned. A loop may execute zero times. Signatures naming Native classes cannot fall back to dynamic values. See the [boundary audit](../zh-cn/GENERIC_AUDIT.md) for conditional expressions and initialization.

## Assign and pass functions

```php
$fn = function (int $a, string $b) {};
$fn = function (int $id, string $name) {}; // OK, different parameter names
$fn = function (int $a) {};                // Compile error, missing parameter
$fn = function (int &$a, string $b) {};    // Compile error, reference mismatch
$fn = fn(int $a, string $b) => $a;         // Compile error, returns int
```

The first strongly typed function assigned to a local fixes its signature. Reassignments, control-flow joins, arguments and return values require an exact match. Compare the parameter count, ordered types, each reference marker and the result type. Ignore parameter names, captures and function bodies.

A function can return its callback parameter directly or assign another callback with the same signature to it. Reassigning the parameter leaves the caller's original closure intact.

Signature matching allows no implicit conversions, covariance or contravariance. Only `mixed` matches `mixed`, and only `void` matches `void`. Calls use positional arguments. A `mixed` parameter accepts different PHP values. The compiler uses the result type to check subsequent expressions.

## Let a callback change the original variables

Add `&` after each type that the callback should be able to modify. Here the callback updates an ID, a name and a flag.

```php
<?php
function apply(std::func<(int &, string &, bool &): int> $fn): void
{
    $id = 1;
    $name = 'Alice';
    $active = false;
    $result = $fn($id, $name, $active);
    var_dump($id, $name, $active, $result);
}

function main(): void
{
    apply(function (int &$id, string &$name, bool &$active): int {
        $id++;
        $name = 'Bob';
        $active = true;
        return $id;
    });
}
```

The program prints `2`, `"Bob"`, `true` and `2` in order. Each `int &` in the signature must match an `int &$id` parameter in the implementation. Call `$fn($id, $name, $active)` directly. The compiler uses the signature to pass references. You can mix both forms. For example, `std::func<(int &, string): void>` passes only the first argument by reference.

Reference parameters support `int`, `string`, `float`, `bool`, `array` and `mixed`. Pass writable arguments. Literals and computed values are invalid. Fixed objects, streams, boxes and Std containers cannot be passed by reference, even to `mixed &`.

## Recover a signature from a dynamic value

```php
$fn = fn(int $id, string $name) => $name;
$array = ['fn' => $fn];

$value = $array['fn']; // var
$read = $array['fn']->toStdFunc<(int, string): string>();
echo $read(1, 'Alice'); // Alice

$read('1', 'Alice'); // Compile error, the first argument must be an int
```

Storing a function in a PHP array or passing it through `var`, `mixed`, `object`, `callable` or `Closure` erases its static signature on the receiving side. The original `$fn` keeps its type. A dynamic value cannot go directly to an interface expecting `std::func`.

`toStdFunc` checks the current value and returns the same closure with the verified static type. It preserves captures without calling the closure, converting arguments or modifying the array. Replacing the array element later leaves the recovered value intact.

| Condition | Outcome |
| --- | --- |
| Statically known signature mismatch, invalid target signature or known non-closure | Compile error |
| Dynamic value is not an anonymous closure, lacks a complete signature or has a different signature | Conversion throws `TypeError` |
| Actual signature exactly matches the target | Conversion succeeds. Calls need no further signature comparisons. |

For example, replacing the array element at runtime with `fn(int $id, string $name) => $id` before conversion changes the result type to `int`. Conversion fails before the first call.

## Store a callback in an object

```php
<?php
class FnObject
{
    public std::func<(string, int): bool> $check;
}

function main(): void
{
    $handlers = std::map<int, FnObject>();
    $item = new FnObject();
    $item->check = fn(string $s, int $n): bool => strlen($s) === $n;
    $handlers[1] = $item;

    $check = $handlers[1]->check;
    var_dump($check('ok', 2)); // bool(true)
}
```

When several callbacks must have the same signature, declare it on a property. The map stores `FnObject` instances. After you read `$check`, the compiler still knows it takes a string and an integer and returns a boolean. You can also call `($handlers[1]->check)('ok', 2)` directly.

Zend and Native classes support both instance and static `std::func` properties. Assign a callback before calling it. For a known signature the compiler either accepts the write directly or reports a mismatch. When the callback comes from a PHP array or a `mixed` variable, a failed check throws `TypeError` before the old value changes.

Callback properties start empty. Use `isset($item->check)` to see whether a callback is bound. For an empty callback, `isset()` returns `false` and `empty()` returns `true`. Use `??` to select a fallback. Calling an empty callback throws a PHP `Error` that you can catch with `catch (Error $e)`.

Both `unset($item->check)` and `$item->check = null` clear the binding. The property keeps its signature and accepts another matching callback. The copy in `$check` remains callable. Static properties follow the same rules.

TypePHP does not support nested generics. You cannot write `std::map<int, std::func<(string, int): bool>>` or use a Std container as a parameter or result type inside `std::func`. For multidimensional arrays, specify the dimensions with `std::array<int, [3, 4]>`.

Inherited property signatures must match exactly. Callback properties do not support reference binding, hooks or default values.

For a write through `$obj->$name`, the Zend instance write handler checks the signature of the actual property. External PHP code and reflection can replace a static closure without going through the instance handler, so TypePHP rechecks Zend static callbacks on read. Native classes require a statically named property.

## Use class names in callbacks

Both parameters and results can name a class. For example, `std::func<(User): User>` takes a user and returns a user. Assignments require the same declared classes after resolving namespaces and imports. Calls can pass subclass instances.

This callback takes a Native object and an ordinary PHP object.

```php
class Options { public int $offset = 1; }

#[Native]
class Item { public int $id = 41; }

#[Native]
class Handler {
    public std::func<(Item, Options): int> $read;
}

function main(): void {
    $handler = new Handler();
    $handler->read = fn(Item $item, Options $opts): int => $item->id + $opts->offset;
    echo ($handler->read)(new Item(), new Options()); // 42
}
```

Both Zend and Native classes can store callbacks whose signatures contain only Zend classes and ordinary PHP types. After storing one in a PHP array, use `toStdFunc` to recover the signature. Recovery checks each class name. A generic `object` declaration cannot stand in for a specific class.

If any parameter or result names a Native class, the callback stays in compiled TypePHP code. Store it on a Native class or pass it through a matching function parameter or result. The compiler verifies the signature once. Zend properties and method signatures cannot contain these callbacks. PHP arrays, `mixed` and `toStdFunc` cannot carry them either. Stored or forwarded callbacks with these signatures can only capture ordinary PHP values by value. Pass Native objects as arguments. A [compile-time inline closure](STD_CONTAINERS.md#compile-time-inline-closures) written directly in a container algorithm can also capture a Native object by value.

## Inline algorithms, typed callbacks and thread entry points

A closure literal makes the body available to the compiler. Where it executes and how values reach it determine whether it can declare widths.

| Context | Compilation and execution | Fixed-width parameters and results |
| --- | --- | --- |
| Direct inline closure in `filter()`, `map()`, `reduce()` or `sort()` | A local C++ lambda runs synchronously within the call and cannot escape. | Allowed under the [algorithm rules](STD_CONTAINERS.md#explicit-widths). Failure to inline is a compile-time error. |
| `std::func` or a closure stored before use | Can be stored, forwarded or returned. Ordinary callbacks may use Zend dispatch. Signatures involving Native classes use the native path. | Prohibited even if the compiler optimizes a particular call into a direct C++ call. |
| `std::thread(fn(...) => ...)` | Dedicated thread creation syntax. The compiler generates a separate entry point from the literal body. It runs in a new thread with its own PHP request. | Prohibited. Arguments, captures and results follow cross-thread transfer rules. |

`NativePropertyTypeLowering` records storage types for algorithm callback slots and exposes `int` or `float` for expression checks. `StdContainerAlgorithmTrait` checks the receiver, element type and signature. `ClosureGenerator` emits a local lambda. A fixed-width signature cannot fall back to a Zend Closure. Algorithms still accept a matching `std::func` and reject PHP callables whose signatures cannot be determined statically.

## Syntax limits

- Parameters support `int`, `float`, `bool`, `string`, `array`, `object`, class names and `mixed`. Results also support `void`.
- Std containers do not support `std::func` as an element type. A `std::map<int, Closure>` can hold closures with different signatures. Use `toStdFunc` to check the signature when reading a value.
- Signatures have fixed arity. Defaults, variadics, reference returns, generators, nullable types and nested generic signatures are excluded. A callback parameter itself cannot be optional, promoted or passed by reference.
- Generic syntax is limited to built-in Std containers, the `std::func` type and their seven conversion keyword methods. User-defined generics are not supported.

## Compiler and PHPX responsibilities

**The compiler** infers and checks signatures. Declaration caches and library stubs retain full parameter and result signatures. A local closure compiled to a direct C++ call needs no Zend object for type recovery. When emitting a Zend Closure, the compiler passes the verified signature to PHPX, including types inferred from the context and body.

A signature naming a Native class uses `std::function` with pointers for Native arguments and results. Assigning or forwarding a matching signature needs no PHPX signature comparison. The caller checks the captured callable before invoking it to prevent a C++ `std::bad_function_call`. Zend callback slots use `IS_NULL` for the empty state without allocating a Closure. The following `arg_info` and `type_id` rules apply only to Zend closures.

**PHPX** stores parameters, reference markers and results in Zend's `arg_info`, including the result of a zero-argument closure. An omitted type differs from explicit `mixed`. All instances of a compiled closure expression share immutable metadata and keep their own captures. Closures without captures also support recovery.

### Exact signature matching

PHPX encodes a fixed signature in a 64-bit `type_id`. The result and each parameter occupy four bits. The low three bits of each parameter identify the type and the high bit marks references. Type codes start at one. Zero indicates a signature that needs a full comparison. The encoding preserves order, avoids hash collisions and works across projects with different registration orders.

| Source | Check at conversion |
| --- | --- |
| PHPX closure with up to 15 parameters and no named classes | Check provenance, arity and fixed signature constraints, then compare IDs |
| PHPX closure with named classes or more than 15 parameters | Compare the complete Zend types and reference flags in order |
| Ordinary PHP anonymous closure | Require complete declarations and compare the Zend signature in order |

PHPX stores the ID in a private prefix of its own signature allocation. It checks the origin of the internal anonymous closure before reading that prefix. Wrappers for named functions and methods cannot bypass initialization rules. Defaults, variadics, generators and reference returns preclude recovery. A successful conversion retains the original closure. Normal parameter and return checks still apply at each call.
