# 泛型回调签名

在具名函数或方法的参数位置，用 `std::func<(参数类型列表): 返回类型>` 描述固定签名。签名只写类型，参数按调用顺序排列。例如 `std::func<(int, string): bool>` 表示接受一个整数、一个字符串并返回布尔值的回调。零参数保留 `()`，无返回值显式写 `void`。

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

## 编译期检查

- 参数和返回值支持 `int`、`float`、`bool`、`string`、`array`、`object` 和 `mixed`。`void` 仅用于返回值。
- 在调用点直接传入显式声明类型的闭包、箭头函数、可静态解析的具名函数一等可调用语法，或转发同签名的回调参数。函数入口要求参数数量、参数类型和返回类型匹配。
- 回调绑定不可重新赋值。调用回调时按位置传值，编译器检查数量和类型，并使用声明的返回类型检查后续表达式。
- 该签名只用于 AOT 直接调用。不能构造 `std::func`、将其声明为属性或作为返回类型。声明缓存和导出的库 stub 必须保留签名。

## 当前限制

首版暂不支持动态 callable、普通变量中保存的闭包、引用参数、默认值、可变参数、可空签名或泛型容器作为回调的参数类型。回调本身也不能作为引用、可选、可变或属性提升参数。

后续若支持可选参数，需在调用端补齐默认值并校验缺省与显式 `null` 的区别。引用参数需要证明来源可写且引用可安全传递。容器参数需要透传[完整容器类型和所有权](TYPE_ANNOTATIONS.md)。这些规则在开放相应签名前需要单独设计和验证。
