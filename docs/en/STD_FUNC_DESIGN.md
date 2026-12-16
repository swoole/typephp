# Generic callback signatures

Use `std::func<(parameter types): return type>` for a fixed callback parameter of a named function or method. List the argument types in call order. For example, `std::func<(int, string): bool>` takes an integer and a string and returns a boolean. Keep `()` for zero parameters and specify `void` when no value is returned.

```php
function length_of(string $text): int
{
    return strlen($text);
}

function measure(std::func<(string): int> $fn, string $text): int
{
    return $fn($text);
}

function forward(std::func<(string): int> $fn): int
{
    return measure($fn, 'abcdef');
}

function finish(std::func<(): void> $fn): void
{
    $fn();
}

function main(): void
{
    var_dump(measure(fn(string $s): int => strlen($s), 'abc')); // 3
    var_dump(forward(length_of(...))); // 6
    finish(function (): void { echo "ok\n"; });
}
```

## Compile-time checks

- Parameter and return types support `int`, `float`, `bool`, `string`, `array`, `object` and `mixed`. Only a return type may be `void`.
- Pass an explicitly typed closure or arrow function directly, use first-class callable syntax for a statically resolved named function, or forward another parameter of the same signature. The compiler checks arity, parameter types and the return type.
- Callback parameters cannot be rebound. Invoke them with positional arguments passed by value. The compiler checks argument count and types and uses the declared result type in subsequent expressions.
- Functions declaring these signatures require direct AOT calls. A `std::func` signature cannot be constructed or used as a property or return type. Declaration caches and exported library stubs preserve the signature.

## Current limits

The first version excludes dynamic callables, closures stored in ordinary variables, reference parameters, defaults, variadics, nullable signatures and generic containers in callback signatures. The callback parameter itself cannot be optional, variadic, promoted or passed by reference.

Future optional arguments would need caller-side default completion that distinguishes omission from explicit `null`. Reference arguments would require checking that the source is writable and can be passed safely by reference. Container arguments would need to preserve the [full type and ownership rules](TYPE_ANNOTATIONS.md). Each extension needs separate validation before use.
