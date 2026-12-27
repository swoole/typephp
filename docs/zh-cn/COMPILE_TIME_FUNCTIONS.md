# AOT 编译期函数与关键词方法

本文档记录 AOT 编译器专有的编译期函数、关键词方法和相关构造入口。它们不是标准 PHP 语法的一部分，普通 PHP 运行时只能依赖 `src/polyfills.php` 提供的兼容占位。

## 全局函数名

TypePHP 不为编译器指令保留全局函数名。以下三个全局名称各有明确的使用位置。

- `std::*` 承载内置函数。`std::readBuffer($str)` 返回 `ReadBuffer`，`std::writeBuffer(int $capacity = 0)` 返回预留指定字节数的 `WriteBuffer`。
- `Type::*` 仅用于编译期注解，例如 `#[MethodsFor(Type::Int)]`。
- `Bin::*` 描述字节宽度、符号和字节序，仅作为[缓冲区](BUFFER.md)数值读写方法的直接格式参数，
  例如 `$r->readInt(Bin::UInt32BE)`。编译器为定宽格式生成 C++ 模板调用，为 `Bin::VarInt` 和 `Bin::UVarInt` 生成直接编解码调用。
  `Bin` 没有运行时类或枚举，不可用于类型声明、反射、变量传递或动态调用。

全局 `ReadBuffer` 和 `WriteBuffer` 是 Zend 运行时类，格式化数值读写是编译器内建操作。
项目中的同名类需放在命名空间中并显式导入。

对象类型断言使用 `std::object()` 或等价的 `toObject()` 关键词方法。

`std`、`Type`、`Bin` 和方法名不区分大小写。类型常量和格式常量的名称区分大小写。

## 关键词方法

下表列出不带泛型的关键词方法。另有六种容器转换方法和一种回调转换方法，见[泛型总览](GENERICS.md)。

| 名称 | 等价行为 | 说明 |
| --- | --- | --- |
| `toAny()` | `std::any($receiver)` | 返回接收者本身，但类型降级为 `mixed/any`。 |
| `toRef()` | `std::ref($receiver)` | 返回接收者引用；参数限制与 `std::ref()` 一致。 |
| `toObject()` | `php::toObject($receiver)` | 可带目标类参数，执行对象转换/检查。 |
| `instanceOf($class)` | `$receiver instanceof $class` | 检查对象所属类型，返回 bool；适用于 typed object、普通 object 和 mixed 中的对象。 |
| `toInt()` | `php::toInt($receiver)` | 转为 native int 表达式。 |
| `toFloat()` | `php::toFloat($receiver)` | 转为 native float 表达式。 |
| `toString()` | `php::toString($receiver)` | 转为字符串表达式。 |
| `toBool()` | `php::toBool($receiver)` | 转为 bool 表达式。 |
| `toArray()` | `php::toArray($receiver)` | 转为数组表达式。 |
| `toStream()` | `php::toStream($receiver)` | 转为 stream 表达式。 |
| `toBigInt()` | `php::BigInt::newInstance($receiver)` | 构造 BigInt。 |
| `toBigFloat()` | `php::BigFloat::newInstance($receiver)` | 构造 BigFloat。 |
| `toDecimal()` | `php::Decimal::newInstance($receiver)` | 构造 Decimal。 |

约束：

- `toAny()`、`toRef()` 不接受参数。
- `toRef()` 只适用于可取引用的接收者。
- 类可以实现 `toInt`、`toFloat`、`toString`、`toBool`、`toArray`。公开、非静态、零参数且返回类型精确匹配的真实方法优先于默认转换。扩展方法不能覆盖内置关键词方法。

`instanceOf()` 接受一个类名参数，支持类名字符串、动态类名表达式和 `ClassName::class`，
也支持命名参数 `class:`。方法名不区分大小写，不能被用户类、接口或 Trait 重新声明，
也不能通过 first-class callable 语法导出。它复用 `instanceof` 运算符的 lowering，
不会调用对象的实际方法或 `__call()`。

```php
$typed->instanceOf(User::class);
$object->instanceOf($className);
$nullable->instanceOf(User::class);  // 接收者为 null 时返回 false
$nullable?->instanceOf(User::class); // 接收者为 null 时返回 null，且不计算参数

if ($value->instanceOf(User::class)) {
    // 已知类的正向分支沿用 instanceof 的静态类型收窄。
    $value->method();
}
```

接收者和类名表达式各计算一次，并保留从左到右的求值顺序。Native Class 沿用现有
`instanceof` 的静态解析限制，使用 `ClassName::class` 时可在编译期判断类型关系；
不会把 Native 指针传入 Zend。

## `std::` 编译期入口

下表列出常用的 `std::` 编译期函数。

| 名称 | 作用 | 主要限制 |
| --- | --- | --- |
| [`std::thread($entry, ...$args)`](STD_THREAD_DESIGN.md) | 将内联匿名函数或箭头函数编译为具名入口，启动工作线程并返回 `Std\Thread`。 | bin Embed、PHP ZTS 和 Swoole 6.3.x（至少 6.3.2）。禁止引用传递。 |
| `std::int($value)` | 显式创建 native int 表达式。 | 需要 1 个值参数。 |
| `std::float($value)` | 显式创建 native float 表达式。 | 需要 1 个值参数。 |
| `std::bool($value)` | 显式创建 native bool 表达式。 | 需要 1 个值参数。 |
| `std::bigInt($value)` | 构造 BigInt。 | 不允许从 float 变量隐式构造。 |
| `std::decimal($value)` | 构造 Decimal。 | float 变量需改用字符串或整型；float 字面量会按原始字面量处理。 |
| `std::bigFloat($value)` | 构造 BigFloat。 | 需要 1 个值参数。 |
| `std::any([$value])` | 将表达式降级为 `mixed/any`；省略参数时，初始值为 `null`。 | Native 对象及包含 Native 对象的 std 容器不能通过它逃逸。 |
| `std::object($value, ClassName::class)` | 检查对象并恢复具体类信息。 | 必须传入 2 个非展开参数，且类名必须能在编译期解析。 |
| `std::ref($target)` | 显式以引用方式传递目标。 | 只接受变量、数组元素或对象属性，且仅可作为调用参数的引用包装器。 |
| `std::expected($condition)` | 标记条件通常为真。 | 只接受一个非展开参数并返回 bool。 |
| `std::unexpected($condition)` | 标记条件通常为假。 | 只接受一个非展开参数并返回 bool。 |

## 泛型容器

TypePHP AOT 文件使用显式类型实参。PHP 运行时无法解析此语法。初始化列表按声明逐项检查。参数、属性和返回值使用相同的[泛型类型](TYPE_ANNOTATIONS.md)，省略末尾的构造括号。

| 创建示例 | 用途 |
| --- | --- |
| `std::array<int, [3, 4]>()` | 创建 3 行 4 列的定长数组。 |
| `std::vector<float>(1024)` | 创建初始长度为 1024 的向量。省略长度时为空。 |
| `std::map<string, int>()` | 创建哈希映射。 |
| `std::orderedMap<int, string>()` | 创建按键排序的映射。 |
| `std::list<int>($raw)` | 从已有值转换为整数键 PHP 数组。允许追加。 |
| `std::dict<string, int>($raw)` | 从已有值转换为 PHP 字典。要求显式键。 |

映射和字典的键限 `int` 和 `string`。list 和 dict 也可以用空括号创建空数组。见[强类型 PHP 数组](TYPED_ARRAYS.md)。

## Std 容器转换关键词方法

六种容器转换方法都把类型写在 `<>` 内，后面的 `()` 留空。类名直接写作 `User`，多维数组写作 `toStdArray<int, [3, 4]>()`。

| 名称 | 作用 | 主要限制 |
| --- | --- | --- |
| `toStdArray<int, 3>()` | 从 Box 恢复容器。 | 在函数顶层首次赋给局部变量。 |
| `toStdVector<int>()` | 从 Box 恢复容器。 | 在函数顶层首次赋给局部变量。 |
| `toStdMap<string, int>()` | 从 Box 恢复容器。 | 在函数顶层首次赋给局部变量。 |
| `toStdOrderedMap<int, string>()` | 从 Box 恢复容器。 | 在函数顶层首次赋给局部变量。 |
| `toStdList<V>()` | 转为整数键强类型 PHP 数组。 | 同契约来源直接赋值；其他来源逐项严格校验键和值。 |
| `toStdDict<K, V>()` | 转为强类型 PHP 字典。 | 键类型只能为 `int` 或 `string`；其他规则同 `toStdList<T>()`。 |

前四种方法检查已有 Box 的种类、元素类型和维度，类型不符时抛出 `TypeError`。例如 `$items = $boxes['items']->toStdVector<int>();` 会保留原 Box，后续替换数组元素不影响该局部变量。后两种方法和泛型 list、dict 的已有值转换共用逻辑。

回调使用第七个泛型转换方法 `$fn = $value->toStdFunc<(User): int>();`。它检查已有匿名闭包的签名，保留原闭包和捕获值。签名不匹配时抛出 `TypeError`。含 Native Class 的回调不能从动态值恢复。详见[回调设计](STD_FUNC_DESIGN.md)。

## 不计入本文清单的机制

- `$array->any()` 是 universal method，映射到 PHP `array_any()`，不是 `std::any()` 编译期函数。
- `Type::*` 是编译期类型描述常量，不是函数。
- keyword extension method 是用户自定义扩展方法机制，不属于固定内置编译期函数清单。

## 实现约束

编译期函数应当在任意合法表达式位置可用，并且在所有路径上保持一致语义：

- `std::any()` 使用统一的降级入口；赋值、参数、返回值、数组元素和运算子表达式共用相同语义。
- `std::ref()` / `toRef()` 在参数解析、SSA 和优化器路径中共用同一个引用包装识别入口。
- 已移除的全局 `objval()` 由 `std::object($value, ClassName::class)` 取代。它与 `$value->toObject(ClassName::class)` 等价，同时允许普通 PHP 项目提供兼容的 `std::object()` polyfill。
- `std::expected()` / `std::unexpected()` 分别生成 `EXPECTED(...)` / `UNEXPECTED(...)`，不产生 PHP 运行时函数调用。

后续重构目标：

- 建立统一的 `CompileTimeFunctionResolver` 或等价模块。
- 在 `parseExpr()` / `detectTypeOfExpr()` / `detectClassOfExpr()` / 参数解析路径中复用同一份编译期函数元信息。
- 继续统一引用包装器在不同表达式路径上的行为。
