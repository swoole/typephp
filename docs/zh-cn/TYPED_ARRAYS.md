# 强类型 PHP 数组

`std::list<T>` 和 `std::dict<K, V>` 使用 Zend Array，保留 PHP 数组的写时复制。前者允许负数、稀疏整数键和 `[]` 追加。后者要求显式提供 `int` 或 `string` 键。即使键都是整数，这两种类型也不能互换传参。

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

## 初始化与转换

- `std::list<int>()` 创建空数组。`std::list<int>([7, 9])` 和 `std::dict<string, int>(['a' => 1])` 在编译期逐项检查字面量。类型实参必填。
- `std::list<int>($raw)` 与 `$raw->toStdList<int>()` 等价。`std::dict<string, int>($raw)` 与 `$raw->toStdDict<string, int>()` 等价。来源表达式只求值一次。可以直接在下标后调用，如 `$input['ids']->toStdList<int>()`。
- 同一契约的来源直接赋值，保留写时复制。普通数组按实际键和值逐项校验，时间复杂度为 O(n)。其他受支持的来源先转成数组。建议只在数据进入强类型边界时转换一次。
- 浮点元素允许接收整数，转换后的值为 `float`，原数组保持不变。其他类型不匹配时抛出 `TypeError`。`std::list<User>($raw)` 要求每个值都是 `User` 的实例，等价的写法是 `$raw->toStdList<User>()`。Native Object 不能存入 Zend Array。
- PHP 将普通数组中的 `'123'` 键规范化为整数。这样的数组无法通过字符串键字典的严格校验。已声明的字符串键字典在遍历时将数字键还原为字符串。

## 写入和传递

普通数组中的引用元素会按转换时的值复制。之后修改外部变量不会改变 List 或 Dict 中的元素。对象仍然指向同一个实例。没有引用元素时，数组继续使用写时复制。

List 和 Dict 也支持 `count()`、`isEmpty()`、`keyExists()`、`contains()`、`getOrDefault()` 和 `copy()`。详见[查询和复制容器](STD_CONTAINERS.md#查询和复制容器)。

单参数 `contains($value)` 会检查元素类型并严格比较。List 和 Dict 还保留 PHP 数组的 `contains($value, $strict)`，对应 `in_array($value, $array, $strict)`。传 `false` 时使用宽松比较。C++ 容器只接受单参数形式。

这六种容器方法使用位置参数。下例中 `$ids` 的元素为整数，双参数形式允许显式选择比较规则。

```php
$ids = std::list<int>([1, 2]);
var_dump($ids->contains(1));          // true
var_dump($ids->contains('1', false)); // true
var_dump($ids->contains('1', true));  // false
```

用 `$list->clear()` 或 `$dict->clear()` 清空数据。不能用 `unset($list)` 删除容器变量。写入 `foreach ($rows as $list[])` 时，每个值都必须符合元素类型。写入指定下标时还会检查键。已知类型不匹配会导致编译错误，动态键或值不匹配会抛出 `TypeError`。

静态键和值须匹配声明。动态键在运行时严格检查。`any` 值允许动态类型。局部变量的复制和引用赋值传递相同契约。按引用调用要求双方的泛型类型完全一致。

允许通过 `count` 等只读操作访问局部强类型数组。禁止 `std::ref()`、元素引用和可能通过动态调用修改数组的路径。普通 `array` 参数无法传递可信的泛型信息。

属性上的直接元素写入会检查类型。动态代码仍可能替换整个属性。对静态可解析且无钩子的属性，读取下标和按值遍历时校验当前元素。复制整个属性得到普通 PHP 数组，可用上面的转换显式恢复类型。另见[泛型容器契约](TYPE_ANNOTATIONS.md)。
