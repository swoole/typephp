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

```php
function append_id(std::vector<int> $ids): void
{
    $ids[] = 7;
}

function names(): std::vector<string>
{
    return std::vector<string>(['Alice', 'Bob']);
}

function main(): void
{
    $ids = std::vector<int>();
    append_id($ids);
    $users = names();
    var_dump($ids[0], $users[1]); // 7, "Bob"
}
```

普通 [Std 容器](STD_CONTAINERS.md)由 PHPX Box 持有。传参时检查容器类型并恢复 C++ 引用，调用者可观察到元素修改。参数不能使用 `&`、默认值、可变参数或属性提升。定长数组与向量不能留空洞，清除元素会重置其值。向量的 `$v[count($v)] = $x` 会越界，追加请用 `$v[] = $x`。

声明容器返回类型的函数供 AOT 直接调用。每条正常路径都必须返回类型完全匹配的值。接收 C++ 容器的局部变量在函数顶层用独立赋值创建。它持有返回的 Box，后续访问复用已检查的引用。

包含 Native Object 的 [Native Container](GLOSSARY.md) 直接通过 C++ 引用传参，由函数局部变量或 Native Class 的请求级静态属性持有 GC 根。禁止通过 Box、Zend Array、动态调用或返回值转移该容器。静态属性的清理见 [Native Class](NATIVE_CLASS_OBJECT.md)。

## 已有值与动态边界

[强类型 PHP 数组](TYPED_ARRAYS.md)保留写时复制。相同契约可按引用传递。局部变量赋值传递契约，普通 PHP 数组或整个动态属性的值需要显式校验。`std::list<int>($raw)` 与 `std::dict<string, int>($raw)` 可直接用作匹配的按值实参或返回值。

数组中已有的 Box 可用 `$items = $boxes['items']->toStdVector(Type::Int);` 取出。该局部变量持有原 Box。六个[转换关键词方法](COMPILE_TIME_FUNCTIONS.md#std-容器转换关键词方法)都保留原有参数写法。

## 元数据

声明缓存及库 stub 保存容器种类、键值类型、解析后的类名和完整维度。声明变更会使相关调用方的缓存失效。库 stub 使用兼容 PHP 的内部元数据，供 TypePHP 重新导入。直接交给 ZendVM 或 OPcache 的文件仍须使用 PHP 语法。回调参数另见[泛型回调签名](STD_FUNC_DESIGN.md)。
