# yield / Generator

Calling a function, method or closure containing `yield` or `yield from` returns a `\Std\FiberGenerator` object. Execution begins on the first iteration or the first call to `rewind()`, `current()`, `key()`, `valid()`, `next()`, `send()` or `throw()`.

The compiler selects one implementation for the entire generator. Standalone `yield` statements, branches, loops and by-value iteration over read-only array parameters can use a stackless state machine. Generators with `yield from`, `$x = yield $v`, exception handlers, calls or uncertain variable lifetimes keep the Fiber implementation. Methods and closures also use Fibers. Both implementations expose the same iterator interface.

## Iteration interop

The following combinations already work:

| Driver | Iterated object |
|---|---|
| TypePHP Native `foreach` | TypePHP Native generator |
| TypePHP Native `foreach` | Zend `Generator` returned by dynamic PHP |
| ZendVM `foreach` | `\Std\FiberGenerator` returned by a TypePHP Native generator |
| TypePHP `yield from` | arrays, `Iterator`, `IteratorAggregate`, Zend `Generator`, `\Std\FiberGenerator` |

`\Std\FiberGenerator` implements `Iterator` with an interface signature consistent with PHP:

```php
rewind(): void
next(): void
valid(): bool
current(): mixed
key(): mixed
send(mixed $value): mixed
throw(Throwable $exception): mixed
getReturn(): mixed
```

The current state machine already covers first and repeated `rewind()`, `next()`/`send()`/`throw()` when not started, calls after closure, automatic integer keys, normal and exceptional `getReturn()`, exception propagation, and executing `finally` when destructing in a suspended state.

## Differences from PHP

### Not a Zend Generator

TypePHP generators return `\Std\FiberGenerator`. The following differences apply when working with Zend generators.

```php
$generator instanceof Iterator;  // true
$generator instanceof Generator; // false
```

Therefore the following differences exist:

- A generator function may declare a `Generator` return type. The runtime object remains a `\Std\FiberGenerator`.
- `Iterator`, `Traversable`, `iterable`, `object`, `mixed`, or union types containing these compatible types can be used.
- `ReflectionGenerator` only accepts Zend `Generator` and cannot be used with `\Std\FiberGenerator`.
- `get_class()`, Reflection class info, and the class name in exception stacks differ from Zend `Generator`.
- No guarantee that `var_dump()`, debug properties, or the internal object layout match Zend `Generator`.
- `\Std\FiberGenerator` is a final runtime-internal type; business code is forbidden from directly instantiating, inheriting, cloning, or serializing it.

### By-reference Generators not supported

The following PHP syntax is not yet supported:

```php
function &values(): iterable
{
    yield $value;
}

foreach (values() as &$value) {
}
```

TypePHP does not support:

- generator functions or methods returning by reference.
- by-reference yield semantics.
- by-reference `foreach` over a generator.
- maintaining element reference identity through a generator.

`current()`, `send()`, `throw()`, and `getReturn()` all return ordinary PHP values; the runtime unwraps `INDIRECT` and `REFERENCE` wrappers and does not return reference containers.

### Parameter limitations

TypePHP generators do not yet support the following parameter declarations:

- by-reference parameters, e.g. `function values(&$value)`.
- variadic parameters, e.g. `function values(...$values)`.
- by-reference variadic parameters, e.g. `function values(&...$values)`.

Ordinary parameters, defaults, union-typed parameters, object parameters, and `$this` in methods can be used. Parameter type checks and constructor property promotion execute when the generator object is created, while the function body remains lazily executed.

### Traversable boundary

`yield from` and TypePHP Native object `foreach` use different underlying paths. `foreach` uniformly drives arrays, ordinary objects, and Zend `Traversable` through PHPX `ForeachIterator`; `yield from` still performs delegation within the generator itself.

This means:

- userland `Iterator`, `IteratorAggregate`, Zend `Generator`, and internal `Traversable` provided by extensions are all iterated through the class's `get_iterator` handler.
- ordinary objects directly traverse the live property table, performing public, protected, and private visibility checks under the current TypePHP class scope.
- `foreach ($iterable as $value)` that does not read the key does not call `Iterator::key()`.
- TypePHP `yield from` detects `IteratorAggregate::getIterator()` returning itself or forming an object cycle, and throws an exception.
- TypePHP Native `foreach` delegates `IteratorAggregate` unwrapping and cycle detection to the Zend iterator handler, keeping behavior consistent with the current PHP runtime.
- the exception type, message text, and stack info for an invalid `getIterator()` return value may not fully match ZendVM.

### Fiber observable differences

The following differences apply primarily to generators that use a Fiber to preserve the C/C++ stack.

- the runtime environment must provide PHP Fibers.
- `Fiber`, internal closures, or TypePHP runtime frames may appear in exception stacks.
- file names, line numbers, and call-stack shapes are not guaranteed to exactly match `ReflectionGenerator` or Zend Generator.
- normal iteration, exception propagation, and `finally` during suspended destructors already have regression tests, but execution order for complex object cycles, request shutdown, process exit, and destructors that throw again may still differ from Zend Generator.
- when a Fiber is forcibly closed, Zend's internal graceful-exit is used to unwind the C++ stack; this object is not a public exception type that business code can catch or rely on.

### yield from differences

Key/value forwarding for arrays, ordinary Iterators, and generators, generator return values, and `send()`/`throw()` delegation are implemented, but the underlying implementation is not the Zend `yield from` opcode:

- delegation is done through the `rewind()`, `valid()`, `key()`, `current()`, `next()`, `send()`, `throw()`, and `getReturn()` methods.
- side effects, exception stacks, and call counts produced by custom Iterator methods should avoid depending on Zend Generator's internal implementation details.
- `yield from` over a non-generator Iterator yields `null`; only Zend `Generator` and `\Std\FiberGenerator` read `getReturn()`.

## Performance differences

A stackless generator stores the resume position, arguments and locals in the generator object. Each `yield` delivers a key and value and returns. On the next call, the generated C++ function resumes at the corresponding label. Array iteration retains an owned array snapshot and the next index. Zend GC can see the retained values. Completion, failure and destruction all release the frame.

The Fiber implementation creates a Fiber on first use. Each `yield` packages the key and value and suspends the call stack until the next resume. Delegation through `yield from` adds further calls. These costs are especially visible for short-lived generators. Backend selection does not affect ordinary array or container `foreach`.

## Incompatibility checklist

The following PHP behaviors currently cannot be relied upon:

- the returned object being a Zend `Generator`.
- `instanceof Generator`.
- `ReflectionGenerator`.
- by-reference generator returns, by-reference yield, or by-reference foreach.
- by-reference or variadic generator parameters.
- debug output and internal properties identical to Zend Generator.
- all internal extension `Traversable` being iterable through Zend iterator handlers.
- Fiber closure, complex destruction, and process exit with exactly the same stack and destruction order as Zend Generator.
