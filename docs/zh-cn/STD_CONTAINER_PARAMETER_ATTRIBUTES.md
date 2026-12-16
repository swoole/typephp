# Std 容器参数

普通 C++ 容器用泛型声明参数，函数入口会自动从 Box 恢复具体类型。只在来源没有静态容器类型时才需要显式调用 `toStd*()`。

[Native Container](GLOSSARY.md) 直接使用 C++ 引用传参。其余容器的存储规则见[泛型容器契约](TYPE_ANNOTATIONS.md)和[强类型 PHP 数组](TYPED_ARRAYS.md)。

```php
function append(std::vector<int> $vec): void
{
    $vec[] = 42;
}

function update_matrix(std::array<int, [2, 3]> $matrix): void
{
    $matrix[1][2] = 42;
}

function update(std::map<string, User> $users): void
{
    $users['alice'] = new User();
}

function visit(std::orderedMap<int, string> $names): void
{
    foreach ($names as $key => $value) {
        echo $key, ':', $value, "\n";
    }
}
```

## 声明规则

- 直接书写泛型类型。`std::array<T, N>` 指定长度，多维形式按从外到内的顺序指定维度。`std::vector<T>` 只指定元素类型。`std::map<K, V>` 和 `std::orderedMap<K, V>` 的键限 `int` 或 `string`。
- 元素类型可以是类名，按当前命名空间和 `use` 别名解析。
- 支持具名函数和方法参数，包括接口、抽象方法和 trait 方法。
- 首版不支持引用、可变、带默认值、构造器属性提升参数，以及 Closure、箭头函数和 Generator 参数。
- 容器内不能保存 Native 对象并通过 Box 参数边界传递；原有 Native 容器逃逸限制不变。
- 参数绑定不能换成其他 Box/值、`unset()` 或被 Closure 按引用捕获；同类型 std 容器赋值仍按现有规则复制内容。元素的读取、更新、追加和遍历继续遵循现有 std 容器规则。

## 调用和生命周期

函数的底层调用 ABI 仍为 `php::Var`，容器仍由 Box 管理生命周期。编译器在入口
检查 Box、容器种类及元素类型，取得具体 C++ 容器引用；不复制容器，也不逐个转换元素。
错误的容器类型、PHP 数组及其他非 Box 实参会产生 `TypeError`。

函数中修改容器内容时，调用者可观察到相同修改：

```php
$vec = std::vector<int>();
append($vec);
var_dump($vec[0]); // int(42)
```

现有动态调用把已知 std 容器转换为 PHP 数组的规则不变。如果通过动态 callable
调用这类函数，需传入实际的 Box 值，而不是已经转换成 PHP 数组的值。
泛型语法仅供 TypePHP AOT 源码使用。

容器契约保存在声明缓存和导出的 library stub 中。修改泛型参数类型会使源文件及依赖它的
调用方重新转换；仅复用缓存时，入口类型恢复仍然保留。
