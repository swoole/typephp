# Typed PHP arrays

`std::list<T>` and `std::dict<K, V>` use Zend Arrays and preserve PHP copy-on-write. Lists allow negative and sparse integer keys and `[]` append. Dictionaries require explicit `int` or `string` keys. An integer-keyed dictionary and a list have distinct parameter types.

```php
class State
{
    public std::list<int> $values = [];
    public std::dict<string, int> $counts = [];
}

function append_id(std::list<int> &$values): void
{
    $values[] = 42;
}

function ids(array $input): std::list<int>
{
    return std::list<int>($input['ids']);
}

function main(): void
{
    $input = ['ids' => [7, 9], 'counts' => ['a' => 1]];
    $values = ids($input);
    $counts = std::dict<string, int>($input['counts']);
    $copy = $values;
    append_id($values);
    var_dump(count($copy), count($values), $counts['a']); // 2, 3, 1
}
```

## Initialization and conversion

- `std::list<int>()` creates an empty list. The compiler checks the entries of `std::list<int>([7, 9])` and `std::dict<string, int>(['a' => 1])` against the explicit type arguments.
- `std::list<int>($raw)` is equivalent to `$raw->toStdList<int>()`. Likewise, `std::dict<string, int>($raw)` and `$raw->toStdDict<string, int>()` share the same conversion. The source is evaluated once. You can chain a method directly after an array access, as in `$input['ids']->toStdList<int>()`.
- Matching contracts use ordinary copy-on-write assignment. Other arrays require an O(n) scan of the actual keys and values. Other supported sources first convert to an array. Convert once when data enters typed code.
- Integer values widen to `float` for floating-point elements. Other mismatches throw `TypeError`. Conversion preserves the source array. `std::list<User>($raw)` requires each value to be a `User` instance. The equivalent method is `$raw->toStdList<User>()`. Zend Arrays cannot hold Native Objects.
- PHP normalizes a key such as `'123'` to an integer in an ordinary array. Such an array fails the string-key check. Iterating an already typed string-key dictionary restores numeric keys to strings.

## Writes and passing

Conversion takes a snapshot of each referenced element. Assigning a new value to the external variable leaves the List or Dict unchanged. Objects keep their identity. Arrays without references retain copy-on-write sharing.

List and Dict also support `count()`, `isEmpty()`, `keyExists()`, `contains()`, `getOrDefault()` and `copy()`. See [looking up and copying elements](STD_CONTAINERS.md#looking-up-and-copying-elements).

The one-argument form `contains($value)` checks the element type and compares strictly. List and Dict also support the PHP array form `contains($value, $strict)`, which calls `in_array($value, $array, $strict)`. Pass `false` for loose comparison. C++ containers accept only the one-argument form.

Use positional arguments for these six container methods. The two-argument form lets you choose the comparison rule for this list of integers.

```php
$ids = std::list<int>([1, 2]);
var_dump($ids->contains(1));          // true
var_dump($ids->contains('1', false)); // true
var_dump($ids->contains('1', true));  // false
```

Use `$list->clear()` or `$dict->clear()` to remove all entries. The compiler rejects `unset($list)`. In `foreach ($rows as $list[])`, each value must match the element type. Indexed writes also check the key. Known mismatches are compile errors. A bad dynamic key or value throws `TypeError`.

Statically typed keys and values must match the declaration. Dynamic keys undergo strict runtime checks. A value type of `any` permits dynamic values. Local copies and reference assignments preserve the contract. Passing by reference requires identical generic types.

Read-only operations such as `count` are supported. Local typed arrays prohibit `std::ref()`, references to elements and dynamic calls that could mutate the array. An ordinary `array` parameter does not carry a trusted generic contract.

Direct property element writes are checked. Dynamic code can still replace an entire property. For statically resolved properties without hooks, indexed reads and by-value iteration check the current element. Copying a whole property yields an ordinary PHP array. Use an explicit conversion to recover its type. See [Generic container types and storage](TYPE_ANNOTATIONS.md).
