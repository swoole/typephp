# TypePHP 术语表

[English](../en/GLOSSARY.md) · [文档目录](README.md)

**Class 指类声明，Object 指类的实例。** 判断类和对象时看它们是否注册到 Zend、如何存储。判断容器时先看底层存储，再看元素类型。调用方式单独判断。

## 类与对象

| 英文术语 | 中文 | 在 TypePHP 中的含义 |
| --- | --- | --- |
| **Native Class** | 原生类 | 用 `#[Native]` 声明的类。编译器生成固定布局的 C++ 类型，只有 TypePHP AOT 代码能使用它。Zend 类表中没有对应的 `zend_class_entry`。 |
| **Native Enum** | 原生枚举 | 用 `#[Native]` 声明的枚举。按值传递，使用紧凑的 C++ 枚举编号，无需对象分配或 GC。只在 AOT 代码中可用。 |
| **Native Object** | 原生对象 | Native Class 的实例。生成的代码用具体类型的 C++ 指针传递对象身份。它没有 `zval` 表示，不能放入 Zend Array、PHPX Box 或 `mixed`。旧文档中的 **Native Class Object** 也指这种实例。 |
| **Zend Class** | Zend 类 | 在 Zend Engine 中注册、具有 `zend_class_entry` 的类。包括普通 TypePHP 类、PHP 脚本声明的类和扩展注册的 PHP 类。 |
| **Zend Object** | Zend 对象 | Zend Class 的实例。底层由 `zend_object` 表示，PHPX 可用 `php::Object` 或 `php::Var` 持有它。PHP 的 `object` 类型指这类对象。 |

例如，`#[Native] class Point {}` 中的 `Point` 是 Native Class，`new Point()` 产生 Native Object。普通的 `class User {}` 是 Zend Class，`new User()` 产生 Zend Object。两个类都可以写在同一份 AOT 源码中。

## 容器与数组

**Native Container（原生容器）专指以 Native Object 为元素的容器。Zend Array 不属于 Native Container。** Map 看值类型，嵌套定长数组看最内层元素类型。这个分类由编译器确定，容器为空或清空后也保持不变。

| 英文术语 | 中文 | 在 TypePHP 中的含义 |
| --- | --- | --- |
| **Std Container** | Std 容器 | TypePHP 的四种 C++ 容器，分别对应 `std::array<T, N>`、`std::vector<T>`、`std::map<K, V>`、`std::orderedMap<K, V>`。元素可以是标量、Zend Object 或 Native Object 等受支持的类型。 |
| **Native Container** | 原生容器 | 上述 Std 容器中直接保存 Native Object 指针的子集。局部和静态容器登记 GC 根，实例容器由所属对象追踪。匹配的 AOT 函数或方法通过 C++ 引用访问同一容器。 |
| **Zend Array** | Zend 数组、PHP 数组 | PHP 的 `array`，底层是 `zend_array`，PHPX 用 `php::Array` 封装。元素以 `zval` 存储，遵循 PHP 数组的写时复制语义。 |
| **Typed PHP Array** | 强类型 PHP 数组 | 带有 `std::list<T>` 或 `std::dict<K, V>` 键值类型约束的 Zend Array。 |
| **PHPX Box** | PHPX 盒装值 | 通过 Zend resource 持有 C++ 值的机制。普通 Std 容器局部变量和高精度数值可使用 Box。Native Container 不能装入 Box。 |

沿用上面的 `Point` 和 `User`，可以按下面的方式判断。

| 表达式 | 分类 | 判断依据 |
| --- | --- | --- |
| `std::map<string, Point>()` | Native Container，属于 Std Container | 值为 Native Object |
| `std::map<string, User>()` | 普通 Std Container | 值为 Zend Object |
| `std::map<string, int>()` | 普通 Std Container | 值为整数 |
| `std::array<Point, 4>()` | Native Container，属于 Std Container | 定长数组的元素为 Native Object |
| `std::list<int>()`、`std::dict<string, int>()` | Typed PHP Array，属于 Zend Array | 使用 PHP 数组存储 |
| `[new User()]`、`[]` | Zend Array | 普通 PHP 数组 |

## 属性与作用域

```php
#[Native]
class Registry
{
    public int $id;
    public static int $count = 0;
    public static array $events = [];

    public static std::map<string, Point> $points;
}
```

- **Instance Property（实例属性）** 随实例存储。每个 `Registry` 实例都有自己的 `$id`。
- **Static Property（静态属性）** 由声明类和属性名确定。Native Class 的静态属性是请求内共享的 AOT 符号，不占实例空间，也不注册到 Zend 属性表或 `$GLOBALS`。
- **属性的归属与值的类型分别判断。** `Registry::$count` 保存整数，`Registry::$events` 保存 Zend Array，只有 `Registry::$points` 是 Native Container。ZendVM 无法直接访问这三个静态属性。

## 运行时与调用

| 术语 | 含义 |
| --- | --- |
| **AOT**（Ahead-of-Time） | 运行前将 TypePHP 源码转换为 C++ 并编译为机器码。AOT 代码可以同时使用 Native Class 和 Zend Class。 |
| **Zend Engine / ZendVM** | Zend Engine 提供 PHP 类型、类表、内存管理等运行时设施。ZendVM 是其中执行 PHP opcode 的虚拟机。 |
| **PHPX** | TypePHP 使用的 C++ 运行时库，提供 PHP 值封装、Zend 接口、Std 容器和 Native GC 等功能。 |
| **Native Call**（原生调用） | AOT 代码直接调用编译器生成的函数或方法实现。普通 Zend Class 的方法也可以采用这种调用方式。 |
| **Zend Call**（Zend 调用） | 通过 Zend 调用机制执行函数、方法或回调。参数和返回值需要符合 Zend 的值表示。 |
| **Native Scalar**（原生标量） | 直接使用 `php::Int`、`php::Float`、`php::Bool` 等存储的标量。保存这类值的容器仍按普通 Std 容器或 Zend Array 分类。 |
| **zval / php::Var** | `zval` 是 Zend 的带类型标签的值。`php::Var` 是 PHPX 持有动态 PHP 值的 C++ 类型。 |

## 所有权与生命周期

| 术语 | 含义 |
| --- | --- |
| **RC / Zend GC** | Zend 通过引用计数管理字符串、数组和对象等值的生命周期，循环垃圾收集器处理不可达的循环引用。 |
| **COW**（Copy-on-Write，写时复制） | PHP 数组按值赋值后可以共享底层存储，发生写入时按需分离。 |
| **Native Heap / Native GC** | Native Heap 存放堆分配的 Native Object。Native GC 从根出发追踪对象间的指针，回收不可达的对象。 |
| **GC Root**（GC 根） | 垃圾回收器开始追踪的入口。原生对象指针槽可以是根，局部和静态 Native Container 通过容器根追踪当前元素。静态属性槽本身由请求管理。 |
| **RINIT / RSHUTDOWN** | PHP 扩展的请求初始化和关闭阶段。Native Container 静态属性在每个请求重新登记根，在 `php::request_shutdown()` 返回后清空键和值。同一 PHP-FPM worker 可复用容器并保留部分容量。 |

## 相关文档

[对象存储与传递](OBJECT_STORAGE_AND_PASSING_MODELS.md) · [Native Class](NATIVE_CLASS_OBJECT.md) · [Std 容器](STD_CONTAINERS.md) · [强类型 PHP 数组](TYPED_ARRAYS.md) · [类型注解](TYPE_ANNOTATIONS.md) · [原生类型](NATIVE_TYPES.md)
