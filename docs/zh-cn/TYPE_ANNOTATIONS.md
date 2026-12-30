# 泛型容器契约与存储

TypePHP AOT 源文件中，创建容器时写 `std::名称<类型实参>(...)`。具名函数和方法的参数、返回值以及类属性直接使用同一个泛型类型。类型实参必须显式指定。类名遵循命名空间和 `use` 别名规则。完整语法见 [Std 泛型](GENERICS.md)。

| 类型 | 存储 | 访问规则 |
| --- | --- | --- |
| `std::array<T, N>` | C++ 定长数组 | 按维度检查索引，不能追加 |
| `std::vector<T>` | C++ 动态数组 | 连续整数索引，`[]` 追加 |
| `std::map<K, V>` | C++ 哈希映射 | 按键查找 |
| `std::orderedMap<K, V>` | C++ 有序映射 | 按键排序 |
| `std::list<T>` | Zend Array | 允许稀疏整数键和追加 |
| `std::dict<K, V>` | Zend Array | 必须显式提供键 |

映射和字典的键限 `int` 或 `string`。只有定长数组支持多维结构。`std::array<int, [3, 4]>` 表示 3 行 4 列，最后一个元素是 `$matrix[2][3]`。`16` 与 `[16]` 等价。维度必须是非负整数字面量，列表不能为空。编译器检查总元素数与存储大小溢出，按完整形状匹配参数和返回值。

## 传参和返回

普通 [Std 容器](STD_CONTAINERS.md)在传参和返回时**按值传递 Box，共享底层 C++ 容器**。调用方和被调用方可以修改同一组元素，无需写 PHP 的 `&`。返回参数本身时，接收返回值的变量也共享该容器。写入时不会触发写时复制。

```php
function update(std::vector<int> $v): std::vector<int>
{
    $v[] = 20;
    return $v;
}

function main(): void
{
    $a = std::vector<int>([10]);
    $b = update($a);
    var_dump($a[1]); // int(20)

    $b[] = 30;
    var_dump($a[2]); // int(30)

    $a[0] = 40;
    var_dump($b[0]); // int(40)
}
```

如果 `foo()` 声明返回 `std::vector<int>`，用 `$a = foo();` 即可保留该次调用返回的 Box。`$v = foo()->toStdVector<int>();` 也保留该次调用返回的 Box，已知返回类型时可以省略恢复方法。`$copy = std::vector<int>(foo());` 则[复制构造](STD_CONTAINER_INITIALIZATION.md)独立向量。若 `foo()` 每次都创建新容器，多次调用得到的容器彼此独立。要复制已经接收的向量，直接使用 `$copy = std::vector<int>($a);`。

普通 Std 容器参数不能使用 `&`、默认值、可变参数或属性提升。声明容器返回类型的函数供 AOT 直接调用，每条正常路径都必须返回类型完全匹配的值。参数绑定和返回值接收都会检查 Box 的类型并恢复 C++ 容器引用。

普通 Array、Vector、Map、OrderedMap 支持在分支、循环和 `try` 中构造、接收函数返回值或通过 `toStd*()` 恢复 Box。用独立赋值语句绑定局部变量，之后可重新绑定到类型完全相同的容器。类型包括元素类型、键类型、定长数组各维长度。遍历该变量期间禁止重新绑定或解除绑定。

```php
function first(bool $load): int {
    if ($load) {
        $v = foo(); // foo() 返回 std::vector<int>
    }
    return empty($v) ? 0 : $v[0];
}
```

赋值尚未执行时，`isset($v)` 为 `false`，`empty($v)` 为 `true`。直接读写、计数、遍历、传参或返回会抛出 `Error`。已绑定的空向量则满足 `isset($v)`。`unset($v)` 后回到未绑定状态。这些规则也适用于持有 Native 对象的局部容器。

`toStd*()` 的结果也可以直接用于下标、计数、遍历、传参和返回，例如 `count($box->toStdVector<int>())`。类型检查失败时抛出 `TypeError`，已有绑定保持不变。

定长数组与向量不能留空洞，清除元素会重置其值。向量的 `$v[count($v)] = $x` 会越界，追加请用 `$v[] = $x`。

[原生枚举](NATIVE_ENUM.md)可以作为 Vector、Array、Map 和 OrderedMap 的值类型。此时容器仅在 AOT 代码内使用，不能装箱或传入 ZendVM。枚举元素按值保存，不需要 GC 根。

包含 Native Object 的 [Native Container](GLOSSARY.md) 直接通过 C++ 引用传参，局部变量和 Native Class 静态属性登记 GC 根，实例容器由所属对象追踪。Native 函数和原生类方法可按值返回容器，调用方持有独立的 GC 根。不能通过 Box、Zend Array 或动态调用传递容器。静态属性的清理见 [Native Class](NATIVE_CLASS_OBJECT.md)。

### 普通局部赋值与已有目标

`$a = $v;` 共享整个容器。给已有的同类型变量赋值会改变其绑定，其他变量仍指向原容器。需要独立容器时用 `$v->copy()`，需要普通 PHP 数组时用 `(array) $v`。多维 Array 的 `$row = $grid[0];` 会复制出保留剩余维度的新容器。见[赋值示例](STD_CONTAINERS.md)。

### 属性的持有方式

Zend Class 的普通 Std 容器属性持有 Box。要在多次读写期间保留同一个向量，可先写 `$items = $obj->items->toStdVector<int>();`。Native Class 直接持有 C++ 容器字段，允许操作元素，禁止替换整个容器。Native Class 的静态字段在请求结束时清理。

## 已有值与动态边界

[强类型 PHP 数组](TYPED_ARRAYS.md)保留写时复制。相同契约可按引用传递。局部变量赋值传递契约，普通 PHP 数组或整个动态属性的值需要显式校验。`std::list<int>($raw)` 与 `std::dict<string, int>($raw)` 可直接用作匹配的按值实参或返回值。

数组中已有的 Box 可用 `$items = $boxes['items']->toStdVector<int>();` 取出。该局部变量持有原 Box。六个[转换关键词方法](COMPILE_TIME_FUNCTIONS.md#std-容器转换关键词方法)统一使用泛型，括号内不传参数。

## 元数据

声明缓存及库 stub 保存容器种类、键值类型、解析后的类名和完整维度。声明变更会使相关调用方的缓存失效。库 stub 使用兼容 PHP 的内部元数据，供 TypePHP 重新导入。直接交给 ZendVM 或 OPcache 的文件仍须使用 PHP 语法。回调参数另见[强类型函数与闭包](STD_FUNC_DESIGN.md)。
