# Runtime initialization of ordinary Std Containers

Use `std::vector`, `std::array`, `std::map` and `std::orderedMap` to construct new containers from PHP arrays, matching containers and Boxes. See [Std Containers](STD_CONTAINERS.md) for basic usage.

## Construction, sharing and copying

**A generic constructor creates an independent container.** A PHP array supplies entries to validate and insert. A matching container or its Box supplies the contents to copy. The result owns a separate Box and storage. Inserting, removing or replacing an element affects only the destination.

| Operation | Result |
| --- | --- |
| `$v = std::vector<int>($data);` with a PHP array | Validate entries and insert them into a new vector |
| `$v = std::vector<int>($box);` with a Box | Check the full type and copy the container |
| `$v = std::vector<int>($other);` with a matching vector | Copy the C++ vector directly |
| `$v = $box->toStdVector<int>();` | Check and share the existing Box |
| Pass a container and return that parameter | The caller, parameter and result share a Box |
| `$dst = $src;` for a whole container | Share the source container and rebind only the destination |

Element copies follow the underlying C++ container's copy rules. Zend Object elements retain object identity. Changes to an object's properties remain visible through both containers. Replacing the destination entry leaves the source entry intact. PHP array elements retain copy-on-write. See [Parameters and returns](TYPE_ANNOTATIONS.md#parameters-and-returns).

```php
function inspect_box($box): void
{
    $shared = $box->toStdVector<int>();
    $copy = std::vector<int>($box);
    $copy[0] = 99;
    $shared[] = 30;
    var_dump($shared[0], count($copy)); // int(10), int(2)
}

function main(): void
{
    $data = [10, 20];
    $original = std::vector<int>($data);
    inspect_box($original);
    var_dump($original[2], count($data)); // int(30), int(2)
}
```

## PHP array keys and shape

A **list** here is a PHP array satisfying `array_is_list($data)`. Keys must be integers `0, 1, …, n-1` in iteration order. TypePHP's `std::list<T>` permits negative keys and holes, so its actual key sequence still needs checking.

| Target | Input requirements | Insertion |
| --- | --- | --- |
| `std::vector<T>` | A list | Append in order, producing one element per entry |
| `std::array<T, N>` | A list of exactly N entries | Write by position without truncation or padding |
| `std::array<T, [R, C]>` | A list of R rows, each a list of C entries | Check each dimension recursively and write the leaves |
| `std::map<K, V>` and `std::orderedMap<K, V>` | A list requires `int` or a fixed-width integer key. For other arrays every stored key must match K | Preserve key-value pairs, including negative and sparse integer keys. Ordered maps sort by key |

Vectors and fixed arrays reject sparse, out-of-order and associative keys. To discard keys explicitly, use `std::vector<int>(array_values($data))`. Fixed arrays require lists only at the declared dimensions. A leaf of type PHP `array` can itself have associative keys. Read the leaf with `$leaf = $fixed[0];` before accessing `$leaf['k']`. The compiler interprets `$fixed[0]['k']` as an extra fixed-array dimension.

Check keys as stored by PHP. A key such as `'0'` normalizes to an integer, while `'01'` remains a string. Keys keep their PHP integer or string category and are never renumbered. After validation, integer keys convert to the declared width. If two keys convert to the same key, the later value wins. Mixed-key arrays cannot satisfy a single map key type.

**Empty arrays.** A runtime value `$empty = [];` is a list and can initialize only integer-keyed maps. Use `std::map<string, int>()` for an empty string-keyed map. The existing explicit empty initializer `std::map<string, int>([])` denotes empty construction at compile time. This spelling remains valid. Vectors accept empty lists. Fixed arrays require the corresponding dimension to have length zero.

## Validation and exceptions

- Evaluate the source once. Select the PHP array, ordinary container or Box path statically when possible. Dispatch a `var` by its actual array or Box value. Reject other runtime values with `TypeError` without invoking `toArray()`.
- Preserve the non-negative integer literal length in `std::vector<int>(1024)`. A dynamic integer does not specify a length.
- Check element types strictly. Widen integers to floating-point values for float elements. Reject `'20'` where an integer is required. A concrete Zend class accepts instances of that class or its subclasses. Read the current value of a PHP reference element without retaining a writable alias.
- A Box must match the container kind, key and element types, concrete class and full dimensions. Vector length is outside its type. A map and an ordered map are distinct, as are shapes `[2, 3]` and `[3, 2]`. Never retry a mismatched Box as a PHP array.
- Diagnose statically known invalid types and initializers at compile time. At runtime throw `TypeError` for invalid sources, Boxes, map keys or element types. Throw `ValueError` for invalid list structure, length or shape. Map key errors report the zero-based iteration position. Fixed array length errors include the expected and actual lengths.
- Construct in independent storage and expose the result only on success. On failure, release partially inserted entries and the temporary Box, preserve the original exception and leave the source and its aliases unchanged.

## Implementation and verification

1. **Compiler dispatch.** Reuse the generic AST and `GenericTrait::parseGenericFactory()`. Distinguish empty construction, vector length, explicit initializers and existing values. Preserve direct C++ writes for literals. For positional lists like `std::map<int, string>(['a', 'b'])` and the ordered equivalent, emit integer keys 0 and 1 at compile time. Literal entries must either all be positional or all have explicit keys. Nonempty string-keyed map initializers require explicit keys.
2. **Copy construction.** Reuse `StdContainerTrait::isSameStdContainerInfo()` and PHPX Box validation. Copy a statically matching container directly. For a Box, check its type before invoking the underlying C++ copy constructor. Preserve the source and avoid intermediate PHP arrays. The four existing `toStd*()` recovery methods keep sharing their source.
3. **PHPX array construction.** Keep iteration, exact type checks and exception cleanup in PHPX. Supply types, dimensions and arguments from the compiler. Reserve capacity for vectors and hash maps using the source count. Keep initial length separate from capacity. Check each key during insertion. Maps need no separate list scan. Handle empty arrays separately because they have no keys to inspect. Check fixed arrays recursively and insert ordered map entries by key.
4. **Integration and verification.** Cover locals, direct arguments and returns, array offsets and expressions with side effects. Inspect generated C++ for single evaluation and direct copies. Use Release builds to measure time and peak memory at several sizes for manual insertion, same-type assignment, Box recovery and copy construction.

These construction rules apply to ordinary Std Containers. The conversion and copy-on-write rules for `std::list` and `std::dict` stay in effect. [Native Containers](GLOSSARY.md) holding Native Objects remain subject to GC root and escape restrictions. Construction from Zend Arrays or Boxes stays forbidden. Native Container copies and returns need a separate ownership design.

## Acceptance matrix

Store each input in a runtime variable before construction. Run map cases for both map kinds.

| Source | Target | Expected result |
| --- | --- | --- |
| `[10, 20]` | `vector<int>`, `array<int, 2>`, maps with `<int, int>` | Success with indices or keys 0 and 1 |
| `[10, 20]` or `[]` | Maps with `<string, int>` | `TypeError` |
| `[]` | `vector<int>`, `array<int, 0>`, maps with `<int, int>` | Success with zero entries |
| `[1 => 10, 0 => 20]` or `[0 => 10, 2 => 20]` | `vector<int>`, `array<int, 2>` | `ValueError` |
| `[-1 => 10, 7 => 20]` | Maps with `<int, int>` | Preserve keys -1 and 7 |
| `['01' => 10]` and `['0' => 10]` | Maps with `<string, int>` | First succeeds, second throws `TypeError` |
| `[0 => 10, 'a' => 20]` | Maps with either key type | `TypeError` |
| `[[1, 2], [3]]` | `array<int, [2, 2]>` | `ValueError` identifying the second row |
| `[1, '2']` | All four kinds with integer values, valid shape and keys | `TypeError` without a partial result |

Also verify mutation in both directions after copying, shared recovery, incorrect Box types, mismatched dimensions, object identity, PHP reference elements, single source evaluation and cleanup after repeated failures at the final entry.
