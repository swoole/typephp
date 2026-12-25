# C++ Native Class 字段设计

> 状态：设计稿（尚未实现）。示例见 `examples/native/cpp-class.stub.php`、`examples/native/my_header.h`、`examples/native/cpp-class.cc`。

## 1. 目标与边界

TypePHP 的 `#[Native]` 类允许用定宽标量（`int8` … `uint64`、`float32`）与 `std::` 容器选择 C++ 字段存储，但字段的 PHP 表达式类型始终是 `int`/`float` 等 PHP 标量，无法直接在 Native Class 中嵌入任意第三方 C++ 值类型（如 `my_lib::Buffer`、`std::map<std::string, std::string>`、`std::shared_ptr<T>`）。

本设计扩展 `#[Native]` 类，使其字段可以直接使用 C++ 类型：

1. `.stub.php` 放宽 `#[Native]` 限制，允许在其中声明 C++ Native Class 的字段布局与方法 ABI；方法体为空，实现由外部 C++ 提供，与 PHP 扩展的 `.stub.php` 语义一致。**普通 `#[Native]` 类由编译器生成构造方法实现；C++ Native Class 只生成 C++ 声明，不生成构造方法或方法实现**（编译器自有的 GC 元数据、`__gc_trace` 与默认析构仍由编译器生成）。
2. `#[CxxType]` 标注的字段为 **opaque 字段**：C++ 侧按值持有 C++ 类型，AOT 编译器禁止 PHP 代码读取或写入这些字段。
3. 同一个 `#[CxxType]` 类可以同时声明普通 PHP 类型属性，这部分保持现有 Native Class 字段语义，允许 PHP 代码读写。
4. 不支持裸指针与引用；需要间接持有 C++ 对象时只允许智能指针。

## 2. 完整示例

`examples/native/cpp-class.stub.php`：

```php
<?php

#[Native]
#[CxxInclude([
    "<cstdint>",
    "<map>",
    "<memory>",
    "<string>",
    "<vector>",
    "my_header.h",
])]
class CppNativeClass {
    #[CxxType(std\string::class)]
    public $myString = "hello world";

    #[CxxType(my_lib\Buffer::class)]
    private $buffer;

    #[CxxType(my_lib\TcpSocket::class)]
    protected $socket;

    #[CxxType("std::shared_ptr<my_lib::Buffer>")]
    private $sharedBuffer;

    #[CxxType(my_lib\Widget::class)]
    private $widget = [0, "", 0.0];

    #[CxxType(uint8_t::class)]
    private $myUint8 = 0;

    #[CxxType(int32_t::class)]
    private $myInt = 100;

    #[CxxType("std::vector<std::string>")]
    protected $myVector = ["java", "php", "cpp"];

    #[CxxType("std::map<std::string, std::string>")]
    protected $myMap = ["language" => "php", "runtime" => "typephp"];

    // 未标记 #[CxxType] 的 PHP 类型属性保持普通 Native 字段语义，可由 PHP 读写
    public int $count = 0;
    public string $label = "ready";

    public function __construct(int $a, float $b, string $c) {}
    public function run(int $x): string { }
}
```

编译器为每个含 `#[CxxType]` 的 C++ Native Class 生成**独立的专用头文件** `<C++ 类名>.h`（本例为 `php_cppnativeclass.h`，不随目标名或源文件路径哈希变化），供外部 `.cc` 稳定包含。生成内容（概念形式，由 `#[CxxInclude]` 与常量默认值共同决定）：

```cpp
#pragma once
#include <phpx.h>
#include <cstdint>
#include <map>
#include <memory>
#include <string>
#include <vector>
#include "my_header.h"

class php_cppnativeclass {
public:
    php_cppnativeclass(php::Int a, php::Float b, php::Str c);
    ~php_cppnativeclass() noexcept = default;
    php::Str run(php::Int x);

    std::string myString = "hello world";
    my_lib::Buffer buffer;
    my_lib::TcpSocket socket;
    std::shared_ptr<my_lib::Buffer> sharedBuffer;
    my_lib::Widget widget{0, "", 0.0};
    uint8_t myUint8 = 0;
    int32_t myInt = 100;
    std::vector<std::string> myVector{"java", "php", "cpp"};
    std::map<std::string, std::string> myMap{{"language", "php"}, {"runtime", "typephp"}};
    php::Int count = 0;
    php::Str label = "ready";
};
```

- 带参构造与方法**只有声明、没有编译器生成的定义**，由 `cpp-class.cc` 提供；`~php_cppnativeclass() noexcept = default;` 由专用头给出，避免强制外部 `.cc` 定义析构。
- 编译器生成的按源文件声明头包含该专用头，使生成的其他翻译单元看到完整字段布局；`php_<target>_runtime_decl.h` 仍只含前向声明等运行时声明。
- 所有常量默认值（包括普通 PHP 类型属性）都以类内默认初始化器写入专用头，C++ Native Class **不生成** `typephp_native_initialize_fields__()` 的实现。

`examples/native/cpp-class.cc` 只需引入该专用头，并定义构造函数与方法；成员初始化列表按 C++ 声明顺序初始化依赖构造参数或需要 C++ 运行时构造的字段：

```cpp
// 由 cpp-class.stub.php 生成；#[CxxInclude] 声明的头文件由该专用头统一引入
#include <php_cppnativeclass.h>

php_cppnativeclass::php_cppnativeclass(php::Int a, php::Float b, php::Str c)
    : buffer(static_cast<std::size_t>(a)),
      socket(buffer),
      sharedBuffer(std::make_shared<my_lib::Buffer>(static_cast<std::size_t>(a))) {
    (void) b;
    (void) c;
}

php::Str php_cppnativeclass::run(php::Int x) {
    return php::Str(std::to_string(static_cast<long long>(x)));
}
```

- C++ 按成员**声明顺序**初始化，而非初始化列表的书写顺序；列表顺序与成员间依赖（如 `socket(buffer)` 要求 `buffer` 先声明）由开发者自行保证，顺序错误可能导致警告或未定义行为。
- `<phpx.h>`、`#[CxxInclude]` 头与类定义在专用头中已就绪，`.cc` 不应重复包含这些头文件。

## 3. 语法规范

### 3.1 `.stub.php` 中的 `#[Native]`

现行规则禁止 `.stub.php` 使用 `#[Native]`（`compiler/src/Preprocessor.php:2016`），且 stub 文件不进入 `$sortedFiles`（`Preprocessor.php:310`）、`genStubWrappers()` 跳过 `nativeObject`（`compiler/src/Translator.php:10069`）。本设计放宽该限制：

- `discoverNativeClassDeclarations()` 与预处理阶段接受 `.stub.php` 中的 `#[Native]` 类（`isPhpFileForNativeDiscovery()` 已按 `.php` 后缀覆盖 `.stub.php`，`Preprocessor.php:181-184`）。
- stub 中声明的方法可以为空体、且**不需要**标记 `abstract`，与 PHP 扩展 stub 一致；编译器只为其生成外部 C++ ABI 声明，由 `.cpp` 提供实现。**普通 `#[Native]` 类仍由编译器生成构造方法与字段初始化实现；C++ Native Class 不生成任何构造方法或方法体。**
- stub 中的函数/方法与参数必须保留显式 ABI 类型（`Preprocessor.php:1476`、`1683` 现有要求不变）。
- lib 模式下导出的 C++ Native Class 仍需按现有规则处理 `#[NoExport]`（`Preprocessor.php:2023`）。

### 3.2 `#[CxxInclude]` 与专用头文件

类级编译期属性，参数为头文件名字符串列表：

- `"<...>"` → `#include <...>`（系统头或头文件搜索路径中的头）
- `"..."` → `#include "..."`（项目本地头）

每个含 `#[CxxType]` 的 C++ Native Class 生成独立的专用头文件 `<C++ 类名>.h`（如 `php_cppnativeclass.h`，名字稳定，不含目标名与源文件哈希）。`#[CxxInclude]` 声明的头写入该专用头，位于 `<phpx.h>` 之后、字段声明之前；生成的按源文件声明头 `#include` 该专用头。`.cpp` 只需包含该专用头，不应重复包含这些头文件。

> 待定：多个 C++ Native Class 共用依赖头时的去重与生成头缓存策略（暂不细究）。

### 3.3 `#[CxxType]`

属性级编译期属性，用于声明字段的 C++ 存储类型，字段本身**不声明 PHP 类型**：

| 写法 | 适用 | 映射示例 |
|---|---|---|
| `Foo\Bar::class` | 普通 C++ 类型（含全局类型与命名空间类型） | `std\string::class` → `std::string`；`my_lib\Buffer::class` → `my_lib::Buffer`；`uint8_t::class` → `uint8_t` |
| `"..."` | 带模板参数的 C++ 类型 | `"std::vector<std::string>"`、`"std::map<std::string, std::string>"`、`"std::shared_ptr<my_lib::Buffer>"` |

规则：

- `::class` 是 PHP 编译期字符串常量，不要求该名字对应真实 PHP 类；编译器把 `\` 替换为 `::` 得到 C++ 限定名，保留原始大小写（`std\string::class` → `std::string`、`my_lib\Buffer::class` → `my_lib::Buffer`、`uint8_t::class` → `uint8_t`）。
- `::class` 完全遵循标准 PHP 名称解析：编译器只取 PHP 解析后的类名字符串，把 `\` 替换为 `::`。在 `namespace Demo;` 中 `std\string::class` 按 PHP 语法就是 `Demo\std\string`（映射为 `Demo::std::string`）；要引用 C++ 全局 `std::string`，应按 PHP 语法写 `\std\string::class` 或先 `use std;` 再写 `std\string::class`。示例 stub 位于全局命名空间，因此直接写 `std\string::class`。
- 字符串形式（如 `"std::vector<std::string>"`）是直接书写的 C++ 类型串，编译器原样使用，不做 `\` → `::` 替换，也不受 PHP 命名空间或 `use` 影响；带模板参数的类型只能写作字符串，因为 PHP 类型语法不支持 `<...>`。
- `#[CxxType]` 字段是 opaque 字段：AOT 阶段禁止 PHP 读取、写入、传引用、`unset`、作为 `std::` 容器元素或通过 `foreach` 访问。
- 生成头中的 C++ 字段名直接使用 PHP 属性名，**不添加** `__private_<class>__` 前缀；读写保护由 AOT 编译器完成，不需要名称修饰。
- 未标注 `#[CxxType]` 的普通 PHP 类型属性继续走现有 Native 字段路径（`NativeClassSupportTrait::getNativeObjectPropertyType()` / `promoteNativeObjectPropertyValue()`），允许 PHP 读写。
- **`#[CxxType]` 只用于属性字段**：stub 中的方法参数与返回类型不包含任何 C++ 类型，仍使用现有显式 ABI 类型（`Preprocessor.php:1476,1683`）。C++ 类型只出现在字段与 `.cc` 实现内部。

## 4. 类型、指针与安全边界

**顶层原则：PHP 侧是 Safe 的（GC 管理、引用安全、类型检查），C++ 侧是 Unsafe 的（手动/RAII 生命周期、无 GC 追踪）。两侧单向隔离：`#[CxxType]` 字段只能包含纯 C++ 类型，不得桥接 PHP 或 Native 对象。**

- 约定上允许：C++ 标量、值语义类、`std::` 容器/字符串、`std::unique_ptr<T>`、`std::shared_ptr<T>`、`std::weak_ptr<T>` 等智能指针（智能指针只指向 C++ 对象）。
- 约定上禁止：裸指针（`T*`）、引用（`T&`），以及 `const` 成员等会破坏默认构造/赋值的声明。
- **字符串形式的 `#[CxxType("...")]` 编译器不做静态安全检查**。C++ 侧本就是 Unsafe 的，`.stub.php` 视为 C++ 代码的一部分而非 PHP 代码；不得在 opaque 字段中桥接 PHP/Native 对象（如 `std::vector<php_cppnativeclass *>`、`zval*`、`php::Var*`），否则会绕过 PHP GC 追踪造成未定义行为，由开发者自行保证。
- PHP 侧的 `std::vector<CppNativeClass>` 仍属 Safe 侧容器：元素实际是 `php_cppnativeclass *`，由 `php::NativeContainerRootFrame` 追踪 GC 根，与 C++ opaque 字段无关，继续遵循现有 `TP-005` 等容器边界。
- 智能指针管理 C++ 堆对象，不涉及 PHP/Native GC 根；`__gc_trace` 仍只标记 Native 指针字段（`NativeClassSupportTrait.php:2586-2592`），无需改动。
- **析构**：opaque 字段的 C++ 析构函数必须是 `noexcept`（`NativeDestroyFn`、`phpx_native_gc.h:43`）。C++ Native Class 的 `~T() noexcept = default;`，不参与 `NativeScalarObject<T>` 特化与栈提升，所有对象走 GC 堆。
- **`__destruct`**：允许在 C++ Native Class 声明 `__destruct`。它不是 C++ 析构函数，而是普通 PHP 方法（`void php_<class>::__destruct()`，stub 声明、`.cc` 实现），由 GC 在调用 `~T()` **之前**自动执行（`phpx/src/core/native_gc.cc:62-65,106-128`）。编译器仍生成其运行时辅助符号（GC 元数据，非 PHP 方法实现）：`__typephp_destructor_state`、`__typephp_finalize_destructor()`、`__typephp_suppress_destructor()`、`_finalize` / `_suppress_finalize` 与 descriptor 项；最多执行一次、`NativeFinalizerChain` 异常传播与构造失败抑制均沿用现有语义。边界：自动执行仅发生在 GC 销毁路径，绕过 GC 直接销毁 C++ 对象不会触发 PHP `__destruct`。
- **Clone**：含 `#[CxxType]` 字段的 C++ Native Class（含继承链上任一父类）**全部禁止 clone**，不允许声明 `__clone()`；虚 clone 路径（`nativeObjectUsesVirtualClone()`，`NativeClassSupportTrait.php:1171-1193`）也必须对这些类关闭，避免生成 `nativeClone<T>()` 的 `T(source)`。确需复制时由 C++ 侧显式提供返回新实例的工厂方法。普通 `#[Native]` 类（无 C++ opaque 字段）的 clone 行为不变。
- **继承链**：Native 继承链不允许混合——普通 `#[Native]` 类只能继承/被继承自普通 `#[Native]` 类，**C++ Native Class 只能继承/被继承自 C++ Native Class**。全 C++ 链上所有类只生成声明，基类构造、成员初始化顺序与虚方法实现由外部 `.cc` 按 C++ 规则负责；派生类专用头 `#include` 基类专用头，编译器仍生成 `__gc_trace`、`_finalize` 链与 descriptor `destroy` 级联。混合链会撞上编译器生成的 `typephp_native_storage_constructor_t` 基类构造与 `nativeClone<T>()`，因此禁止。
- **PHP 侧别名语义**：C++ Native Class 的对象变量是 `php_<class> *`（`AssignOpTrait.php:49/310/908` 等用 `getNativeStorageType()` 声明），PHP 层的赋值、传参、写入 Safe 侧 `std::` 容器、下标读取都是复制该指针的**浅拷贝别名**，全部指向同一个 Native Heap / C++ 对象；通过任一别名调用方法或读写 PHP 类型属性都作用于同一实例，生命周期由 GC 根保证。禁止 `clone` 仅禁止「创建新 C++ 对象的深拷贝」（`nativeClone` / `copyObject`），不影响上述别名传播。
- **初始化与析构顺序**：C++ 按成员声明顺序构造、逆序析构；`.cc` 初始化列表顺序、成员间依赖（如 `socket(buffer)`）及派生类对基类构造的调用均由开发者自行保证，顺序错误可能导致警告或错误。

## 5. 常量默认值规范

`#[CxxType]` 字段的默认值必须是**编译期常量表达式**（标量字面量、常量、常量算术、嵌套常量数组），可由 `ConstantExpressionValidator`（`compiler/src/Transform/ConstantExpressionValidator.php:75`）与 `NativeGlobalTypeResolver::evaluateConstantExpression()`（`compiler/src/NativeClass/NativeGlobalTypeResolver.php:193`）静态求值。禁止变量、函数调用与运行时表达式。

| 目标 C++ 类型类别 | PHP 默认值 | 生成头中的默认初始化器 |
|---|---|---|
| 标量 / `std::string` | `"hello"`、`0`、`100` | `= "hello"`、`= 0`、`= 100`（赋值式，避免窄化花括号初始化） |
| 序列容器（`std::vector` / `std::list` / `std::deque` / `std::set`） | `["java", "php", "cpp"]` | `{"java", "php", "cpp"}` |
| 定长数组 `std::array<T, N>` | `[1, 3, 5]` | `{1, 3, 5}`（元素数必须等于 N） |
| 映射容器（`std::map` / `std::unordered_map` / `std::ordered_map`） | `["language" => "php"]` | `{{"language", "php"}}` |
| 普通 C++ 类（构造实参列表） | `[0, "", 0.0]` | `my_lib::Widget widget{0, "", 0.0};`（统一花括号，由 C++ 重载决议选择普通构造函数） |
| 智能指针 / 无默认值字段 | 省略 | 仅声明 `T field;` |

补充规则：

1. **空列表 `[]`**：生成 `T field{};`，对容器表示空容器，对普通 C++ 类表示值初始化/默认构造。
2. **键约束**：映射 defaults 的键只能是与目标 `K` 匹配的 `int` 或 `string` 常量，且同一数组内键类型一致（与 `StdContainerTrait::parseStdMapKeyType()` 的约束一致）。
3. **列表形态**：序列容器与普通 C++ 类只接受无键或从 0 连续整数键的 list；映射容器要求显式键；混合 list 与 map 键（如 `[1, "a" => 2]`）拒绝。
4. **嵌套**：常量数组可逐层递归转换，如 `["a" => [1, 2]]` → `{{"a", {1, 2}}}`；元素类型必须与目标 C++ 类型兼容。
5. **默认值生成位置**：常量默认值生成到独立专用头 `<C++ 类名>.h` 的类内默认初始化器；`.cc` 构造函数只显式初始化依赖构造参数或需要 C++ 运行时构造的字段（C++ 中成员初始化列表会覆盖类内默认初始化器）。
6. **不生成 `typephp_native_initialize_fields__()`**：C++ Native Class 的类内默认初始化器已覆盖所有常量默认值，包括普通 PHP 类型属性；该 initializer helper 仅用于普通 `#[Native]` 类，避免对已初始化的 opaque 字段再次执行 `this_.field = ...`（对禁赋值类型如 `my_lib::TcpSocket` 会直接编译失败）。
7. **智能指针不由常量列表构造**：`std::make_unique` / `std::make_shared` 是 C++ 表达式而非 PHP 常量，必须由 `.cc` 初始化列表提供。

### 5.1 圆括号与花括号的判定规则

编译器不做 C++ 重载决议，也无法判断自定义 C++ 类型是否提供 `std::initializer_list` 构造，因此**不按「是否 STL 容器」分派**。统一规则如下：

1. **单值标量默认值**（任意目标类型）→ **赋值式** `T field = <literal>;`，不触发花括号窄化检查（例如 `uint8_t myUint8 = 0;`）。
2. **数组/list/map 常量默认值**（无论目标是 STL 容器、自定义容器、普通 C++ 类还是 aggregate）→ **统一花括号初始化** `T field{...};` / `T field{{k, v}, ...};`，把重载决议交给 C++ 编译器：
   - `std::vector<std::string> myVector{"java", "php", "cpp"};`
   - `std::map<std::string, std::string> myMap{{"language", "php"}};`
   - `my_lib::Widget widget{0, "", 0.0};`（无 `initializer_list` 构造时走 `(int, std::string, float)` 构造函数）
   - 自定义容器 `my_lib::Vector<int> v{1, 3, 5};`（有 `initializer_list` 构造时自然命中）
3. **圆括号是显式例外**，一期不自动使用。仅当开发者明确需要绕过 `initializer_list` 重载或花括号窄化检查时，通过显式标记（如 `#[CxxCtorArgs]`，二期）生成 `= T(args...)`；在此之前应省略 stub 默认值，改在 `.cc` 初始化列表中手写圆括号构造。
4. **普通 C++ 类遇到带键数组** → 拒绝；带键数组只用于映射类容器。

花括号统一化的代价是列表初始化会启用 C++ 窄化检查（如 `uint8_t{300}`、`float{0.1}` 会报错；可精确表示的常量如 `float{0.0}` 合法）。这类场景由 C++ 编译器诊断，按第 3 条处理。

## 6. 编译器实现要点

| 模块 | 改动 |
|---|---|
| `CompileTimeAttributeRegistry` / `src/polyfills.php` | 注册 `CxxInclude`（类级、字符串列表）、`CxxType`（属性级、类型参数）；同步 `CompileTimeAttributeRegistryTest` 的期望列表 |
| `Preprocessor.php` | 放宽 `.stub.php` + `#[Native]`；确认 `isPhpFileForNativeDiscovery()` 已覆盖 `.stub.php`；放宽 `parseClassPropertyDef()` 对 `#[CxxType]` 字段的 PHP 类型要求；把 `cxxType` / `cxxDefault` 写入 `PropertyDef` |
| `NativePropertyTypeLowering` / `Visitor.php` | 与定宽标量 lowering 并列处理 `#[CxxType]`，或直接由 `Preprocessor` 记录；保持普通定宽字段不受影响 |
| `NativeClassSupportTrait::getNativeObjectPropertyCppName()` | 对 `#[CxxType]` 字段返回原始属性名；其余 private 字段保留 `__private_<class>__` 前缀 |
| `NativeClassSupportTrait::genNativeObjectDeclarations()` | 为 C++ Native Class 生成独立专用头 `<C++ 类名>.h`（含 `#[CxxInclude]`、C++ 字段声明与常量默认初始化器、方法与构造声明、`~T() noexcept = default;`）；按源文件声明头包含该专用头 |
| `NativeClassSupportTrait::genNativeObjectRuntimeDefinition()` | 普通 `#[Native]` 类保持现状；C++ Native Class **不生成**构造方法、`typephp_native_initialize_fields__()` 与方法定义，仅保留编译器自有的 GC 元数据、`__gc_trace` 与 `__destruct` 的 finalizer 辅助符号 |
| `Translator.php` / `genStubWrappers()` | stub 中 Native 类方法生成外部 C++ ABI 声明供 `.cpp` 实现；生成并导出 C++ Native Class 专用头 |
| 读写诊断 | `PropertyAccessTrait`、`AssignOpTrait`、`CompilerBase` 对 `#[CxxType]` 字段统一报「opaque C++ field cannot be accessed from PHP」 |
| 生命周期与优化 | 含 `#[CxxType]` 字段的类不生成 `NativeScalarObject<T>` 特化、关闭栈提升与 `NativeStackSlot` / `copyObject`；关闭 `nativeObjectUsesVirtualClone()` 与虚 clone；AOT 阶段禁止 `clone` 与 `__clone()` 声明；禁止 Native 继承链混合 |

## 7. 实现分期

- **一期（最小闭环）**：放宽 stub 限制；`#[CxxInclude]` 与 `#[CxxType]` 注册与 C++ Native Class 专用头输出；只生成声明、不生成方法/构造实现；常量默认值（标量、序列、映射、构造实参）；opaque 读写诊断；PHP 类型属性共存；基础生命周期约束。
- **二期**：更复杂的 C++ 构造表达式；跨 TU 的 C++ Native 类复用与库模式发布边界；若确有纯值语义需求，再评估按类型可拷贝性受限开放 clone。

## 8. 相关文档

- [Native Class Object 设计](NATIVE_CLASS_OBJECT.md)：定宽字段与普通 Native 属性语义。
- [混合 C++/PHP](MIXED_CPP_PHP.md)：`.stub.php` 声明外部 C++ 符号的既有机制。
- [AOT 与 PHP 不兼容特性清单](INCOMPATIBLE_PHP_FEATURES.md)：现行 `.stub.php` 与 `#[Native]` 边界（实现后需同步更新）。
