# C++ Native Class 字段设计

**一期实现中。** TPC 已支持 `.stub.php` 中的 `#[Native]` 类。第 7 节列出完整验收目标。

## 1. 目标与一期范围

C++ Native Class 让 TypePHP 在 Native Object 内直接存放第三方 C++ 值，例如缓冲区、套接字和智能指针。PHP 调用有明确类型的方法，C++ 负责管理这些资源。普通 `#[Native]` 类的定宽标量、容器、构造和克隆规则保持不变。

### 1.1 方法实现与字段存储

**文件后缀决定谁实现方法，`#[CxxExtends]` 或 `#[CxxType]` 决定是否采用 C++ Native Class 对象模型。** 每个类独立判断，同一个 stub 可以同时声明两类 Native Class。

| 类的声明 | 字段与对象模型 | 具体方法的实现 | TPC 为该类生成的文件 |
|---|---|---|---|
| 普通 `.php` 中的 `#[Native]` | 普通 Native Class | TPC 编译 PHP 方法体 | 沿用现有生成流程 |
| `.stub.php` 中的 `#[Native]`，无 `#[CxxExtends]` 和 `#[CxxType]` | 普通 Native Class | 开发者提供 `.cpp` | **仅 `.h`** |
| `.stub.php` 中的 `#[Native]`，声明 `#[CxxExtends]` 或至少一个 `#[CxxType]` 字段 | C++ Native Class，允许混合字段 | 开发者提供 `.cpp` 或 `.cc` | 专用 `.h` 和 `.gc.cc`，见第 6 节 |

在 `.stub.php` 中，类上的 `#[CxxInclude]` 或 `#[CxxExtends]` 都隐含 `#[Native]`。显式标注仍然有效。只有 `#[CxxInclude]` 时，类是普通 Native Class。普通 `.php` 文件不能使用 `#[CxxInclude]`、`#[CxxExtends]` 或 `#[CxxType]`。

### 1.2 普通 Native stub 示例

`counter.stub.php` 没有 `#[CxxExtends]` 或 `#[CxxType]`。`NativeCounter` 不需要 `final`，`$value` 是普通 Native 属性，可以在 PHP 中直接读写。

```php
<?php
#[Native]
class NativeCounter
{
    public int $value = 0;

    public function add(int $delta): int {}
}
```

TPC 只生成 `php_nativecounter.h`，其中定义类布局并声明 `add`。开发者在 `counter.cpp` 中提供唯一定义。

```cpp
#include <php_nativecounter.h>

php::Int php_nativecounter::add(php::Int delta) {
    value += delta;
    return value;
}
```

执行 `$counter = new NativeCounter(); $counter->add(3);` 后，PHP 读取 `$counter->value` 得到 `3`。字段默认值、可见性、继承、虚分派、克隆和 GC 沿用普通 Native Class 规则。外部方法的空 stub 不代表无副作用，缺少逃逸或纯度证明时不能据此启用栈提升等优化。

### 1.3 C++ Native Class 隐式 final

只要符合第 1.1 节中任一 C++ Native Class 条件，就适用以下规则。

- `.stub.php` 中的具名 `#[Native]` 类可以省略 `final`，也可以显式写出。编译器在检查 PHP 继承关系前设置有效的 `final` 标志，并在 C++ 类定义中始终生成 `final`。
- 允许通过 `#[CxxExtends]` 公开继承一个外部 C++ 类。禁止 PHP `extends`、`implements`、Trait、`abstract`、`__clone()` 和 `clone`。其他 PHP 类也不能继承它，即使子类先于父类被发现。
- `#[CxxType]` 字段对 PHP 完全不可见。未标注的属性继续遵循普通 Native Class 的类型、可见性、读写和 GC 规则。
- 每个对象只在 Native Heap 构造一次。PHP 赋值、传参和存入受支持的强类型容器只复制对象指针。对象不能进入 ZendVM 动态调用、`var` 或 PHPX Box。

## 2. 同时使用 C++ 基类与 opaque 字段

[cpp-class.stub.php](../../examples/native/cpp-class.stub.php) 声明布局与方法 ABI。[my_header.h](../../examples/native/my_header.h) 定义示例依赖。PHP 可以访问 `$count` 和 `$label`，即使 `$myString` 声明为 `public`，PHP 也不能访问它。

```php
<?php

#[CxxInclude([
    "<cstdint>",
    "<map>",
    "<memory>",
    "<string>",
    "<vector>",
    "my_header.h",
])]
#[CxxExtends(my_lib\BufferBase::class)]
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

    public int $count = 0;
    public string $label = "ready";

    public function __construct(int $a, float $b, string $c) {}
    public function run(int $x): string {}
}
```

编译器生成独立头文件 `php_cppnativeclass.h`。以下省略 GC 声明和逐字段检查。四个删除的特殊成员函数防止 C++ 复制或移动对象后，`socket` 仍引用原对象的 `buffer`。

```cpp
#pragma once
#include <phpx.h>
#include <cstdint>
#include <map>
#include <memory>
#include <string>
#include <type_traits>
#include <vector>
#include "my_header.h"

class php_cppnativeclass final : public my_lib::BufferBase {
public:
    php_cppnativeclass(php::Int a, php::Float b, php::Str c);
    ~php_cppnativeclass() = default;
    php_cppnativeclass(const php_cppnativeclass &) = delete;
    php_cppnativeclass(php_cppnativeclass &&) = delete;
    php_cppnativeclass &operator=(const php_cppnativeclass &) = delete;
    php_cppnativeclass &operator=(php_cppnativeclass &&) = delete;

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

[cpp-class.cc](../../examples/native/cpp-class.cc) 定义构造函数和方法。先检查容量，再转换为 `std::size_t`。先构造 `my_lib::BufferBase`，再用其受保护的 `capacity()` 初始化 `buffer`。成员按声明顺序初始化，故 `buffer` 必须声明在 `socket` 和 `sharedBuffer` 之前。成员按相反顺序析构。

```cpp
#include <php_cppnativeclass.h>
#include <limits>
#include <stdexcept>

namespace {
std::size_t checkedCapacity(php::Int value) {
    if (value < 0 || static_cast<std::uintmax_t>(value) > (std::numeric_limits<std::size_t>::max)()) {
        throw std::invalid_argument("Buffer capacity is out of range");
    }
    return static_cast<std::size_t>(value);
}
}  // namespace

php_cppnativeclass::php_cppnativeclass(php::Int a, php::Float b, php::Str c)
    : my_lib::BufferBase(checkedCapacity(a)),
      buffer(capacity()),
      socket(buffer),
      sharedBuffer(std::make_shared<my_lib::Buffer>(buffer.size())) {
    (void) b;
    (void) c;
}

php::Str php_cppnativeclass::run(php::Int x) {
    return php::Str(std::to_string(static_cast<long long>(x)));
}
```

## 3. 声明与 ABI

### 3.1 Stub 方法

两种 stub 都支持 `public static function limit(int $value): int {}`。以 Native 类 `Reader` 为例，TPC 在生成的类中声明 `static php::Int limit(php::Int value);`，在源文件中实现时省略 `static`。调用 `Reader::limit(42)` 无需构造 `Reader`，并沿用实例方法的 C++ 异常转换机制。

```cpp
// reader.cpp
#include <php_reader.h>

php::Int php_reader::limit(php::Int value) {
    return value < 0 ? 0 : value;
}
```

两类 Native stub 中的具体方法均以空方法体声明，TPC 不生成这些方法的实现。参数和返回值沿用现有 stub 的显式 ABI 类型及构造、析构方法的签名规则。`#[CxxType]` 不能修饰参数或返回值。方法名和参数声明复用 Native ABI 的名称映射及 `getNativeMethodParameterDeclarations()`，外部实现以生成头为准。

**普通 Native stub** 保留普通类的构造和析构流程。声明了 `__construct` 或 `__destruct` 时，由 `.cpp` 实现对应的 Native 成员方法。TPC 把字段初始化和调用这些方法的内部辅助代码放在头文件中。开发者不需要重写普通类的 C++ 构造或销毁逻辑。

**C++ Native Class** 将 `__construct` 映射为 C++ 构造函数 `T(args...)`，没有第二个可调用的 `__construct` 成员。禁止 PHP 显式重调构造函数。省略 `__construct` 时，头文件声明 `T()`，开发者在 `.cc` 中定义，可在类外写 `T::T() = default`。若声明 `__destruct()`，开发者另行实现 `void T::__destruct()`，详见第 4 节。库模式沿用 `#[NoExport]` 约束，一期不发布外部类 ABI。

本地 stub 函数、实例方法和静态方法都可以接收和返回具体 Native Object，C++ 签名使用有类型的指针。含 Native Object 的 Std 容器可以作为参数传递。例如，`std::map<string, Reader> $items` 对应 `php::StdMap<php::Str, php_reader *> &items`。该引用仅在调用期间有效。可以返回其中的对象或整个容器。详见[逐项验证结果与编译诊断](NATIVE_CLASS_OBJECT.md#91-native-调用验证)。

返回含 Native Object 的容器时，生成的 C++ 函数返回 `void`，第一个参数是调用方已登记 GC 根的结果容器引用。实现应在调用期间写入结果，不能缓存输出引用。

```php
// reader.stub.php
#[Native]
function copyReaders(std::map<string, Reader> $items): std::map<string, Reader> {}
```

```cpp
// reader.cpp
void php_copyreaders(php::StdMap<php::Str, php_reader *> &result,
                     php::StdMap<php::Str, php_reader *> &items) {
    result = items;
}
```

### 3.2 `#[CxxInclude]` 与头文件

类级属性接受头文件名字符串列表。`"<map>"` 按系统或配置的头文件搜索路径解析。`"my_header.h"` 相对 **stub 所在目录** 解析，生成头必须能从构建目录找到同一文件。缺失本地头、空路径、换行或非法引号应定位到属性报错。按首次出现顺序去重，保留头之间的依赖顺序。

每个目标在自己的生成目录中输出 `<cpp_class_name>.h`，文件名不含目标名或源文件哈希。同一目标内名称冲突时报错。头文件先引入 `<phpx.h>` 和所需标准头，再引入声明的依赖。生成的按源文件声明头与外部 `.cc` 都包含此专用头。`php_<target>_runtime_decl.h` 只承担前向声明等运行时声明。

### 3.3 `#[CxxExtends]` 与 C++ 单继承

类级属性只能出现一次，接受一个位置参数。`::class` 和字符串的解析遵循第 3.4 节。`#[CxxExtends("my_lib::Reader<int, 4>")]` 表示一个模板基类。模板参数中的逗号不分隔基类。拒绝空类型、数组、重复属性、多个参数、`"A, B"`、访问修饰符和 `virtual`。

```php
<?php
#[CxxInclude(["my_header.h"])]
#[CxxExtends(my_lib\BufferBase::class)]
class NativeReader
{
    public function __construct(int $capacity) {}
    public function read(): string {}
}
```

即使没有 opaque 字段，上例也生成 `class php_nativereader final : public my_lib::BufferBase`。外部 `.cpp` 在成员初始化列表中调用基类构造函数。省略基类初始化器时，基类必须能在此处默认构造。

- PHP 只认识 `NativeReader`。基类名独立保存，不写入 PHP 的 `ClassDef::extends`，不注册 PHP 父类、继承成员或 `instanceof` 关系。PHP 只能调用 stub 声明的方法。C++ 实现按访问权限调用基类方法。
- 专用头必须能看到完整、可派生且可安全析构的基类。允许抽象基类，但派生类必须实现全部纯虚方法，签名按实际 C++ ABI 匹配。无法用 stub ABI 表达的重写由开发者在外部适配基类中完成。生成头在类定义后检查 `static_assert(!std::is_abstract_v<php_nativereader>)` 和 `static_assert(std::is_nothrow_destructible_v<php_nativereader>)`。
- Native GC 始终拥有完整对象。基类及其子对象和 opaque 字段一样，不得持有 GC 引用。基类指针只允许在对象存活期间借用，不能保存为 GC 根、转换为 PHP 对象或用于 `delete`。分配、标记、身份比较及销毁使用完整派生对象的地址和 descriptor，不能假设基类子对象位于零偏移。

### 3.4 `#[CxxType]` 与访问检查

| 写法 | 解析规则 |
|---|---|
| `my_lib\Buffer::class` | 按 PHP 的命名空间和 `use` 解析，保留大小写，将 `\` 替换成 `::`。无需存在同名 PHP 类。 |
| `\std\string::class` | 全局 `std::string`。在 `namespace Demo` 下，未导入的 `std\string::class` 会解析为 `Demo::std::string`。 |
| `"std::vector<std::string>"` | C++ 类型串不参与 PHP 名称解析。模板类型使用字符串，最终由 C++ 编译器验证。 |

字段必须是无 PHP 类型的非静态实例属性。拒绝 PHP 的读取、写入、复合赋值、取引用、`isset`、`unset`、下标、`foreach` 和容器传递。所有路径在 AOT 阶段报告 `opaque C++ field cannot be accessed from PHP`，不能回退到动态访问。

C++ 字段直接使用 PHP 属性名。编译器拒绝非法 C++ 标识符、关键字、保留名称及与生成成员或方法冲突的名称。普通私有字段保留 `__private_<class>__` 前缀。

### 3.5 字段类型检查

允许 C++ 标量、值类型、容器及指向纯 C++ 对象的 `std::unique_ptr`、`std::shared_ptr`、`std::weak_ptr`。两种类型写法都要在生成头中逐字段检查解析后的真实类型，包括类型别名。以下用 `buffer` 示意，实际生成时每个检查使用独立作用域。

```cpp
using Field = decltype(php_cppnativeclass::buffer);
static_assert(!std::is_pointer_v<Field> && !std::is_member_pointer_v<Field>);
static_assert(!std::is_reference_v<Field> && !std::is_const_v<Field>);
static_assert(!std::is_base_of_v<php::Variant, Field>);
static_assert(!std::is_same_v<std::remove_cv_t<Field>, zval>);
static_assert(std::is_object_v<Field> && std::is_nothrow_destructible_v<Field>);
```

这些检查只覆盖顶层类型。`.stub.php` 中的 C++ 类型和外部 `.cc` 属于受信任的 C++ 代码。开发者必须保证 opaque 字段内部不保存 PHP 值、`zval *`、`php::Var`、Native 指针或捕获它们的回调，包括嵌套容器和智能指针。GC 不扫描这些字段。`TcpSocket` 内部可以借用同一对象中先构造、后析构的纯 C++ `Buffer`，借用不能超出其生命周期。

## 4. 生命周期与异常边界

对于从 TypePHP 发起的 C++ 调用，`tpc` 在进入外部实现前检查无法证明非空的对象实参，包括构造函数参数。若实现为声明返回 `Item` 的函数或方法返回 `nullptr`，调用方会立即抛出 `Error`。允许返回空指针时，应在 stub 中声明 `?Item`。这些检查保留原生指针类型。C++ 代码直接调用其他 C++ 代码时，由实现者自行遵守约定。

第 4.1、4.2 节规定 C++ Native Class 的生命周期。第 4.3 节的外部调用异常处理适用于两类 Native stub。

### 4.1 构造与发布

现有 `NativeClassSupportTrait::genNativeObjectRuntimeDefinition()` 生成的构造函数会捕获 PHP 构造体异常，调用 `php::nativeConstructorFailed()`。外部 C++ 构造函数直接抛出时，`php::nativeConstructObject<T>()` 会放弃未完成构造的存储。因此一期采用以下顺序。

1. **分配前**，调用方将所有仍然存活的 Native 参数登记为 GC 根。分配可以触发回收。按 descriptor 的 `sizeof(T)` 和 `alignof(T)` 分配并临时登记对象存储，随后调用 placement new。
2. **构造期间**，包括基类构造、成员初始化列表和构造函数体，不得发布 `this`、回调 PHP、触发 Native GC 或挂起执行。此时 `__gc_trace` 不能安全遍历尚未构造的字段。需要回调或发布自身的逻辑应移到构造成功后显式调用的第二阶段方法，例如 `start()`。
3. **成功时**，在下一个可能触发 GC 的操作之前，将结果保存到可追踪的根或字段。此后 PHP 可以通过任意合法别名操作同一实例。外部方法在可能触发 GC 的调用期间也必须保护仍存活的 Native 临时值。
4. **失败时**，C++ 逆序销毁已完成构造的成员和基类子对象，分配辅助函数放弃存储，随后由调用边界处理异常。不得对未完成构造的对象执行 `~T()`、`__destruct()` 或再次释放存储。第二阶段方法失败时对象已完整构造，按正常 GC 规则处理。

### 4.2 可达性与销毁

- `__gc_trace` 只沿普通 Native 指针属性及普通强类型容器里的 Native 元素追踪。PHP 侧的 `std::vector<CppNativeClass>` 保存 `php_cppnativeclass *`，局部容器由 `php::NativeContainerRootFrame` 保护，容器字段随所属对象追踪。现有 `TP-005` 容器边界继续生效。
- 禁止 `NativeScalarObject<T>` 特化、栈提升、`NativeStackSlot`、`copyObject`、`nativeClone<T>()` 和虚 clone。业务上需要复制数据时，工厂必须经 Native GC 分配新实例。外部代码不得手动 `delete`、移动或析构受管实例。
- 若声明了 `__destruct()`，编译器保留 `__typephp_destructor_state`、`__typephp_finalize_destructor()`、`__typephp_suppress_destructor()` 及 descriptor 的 `_finalize`、`_suppress_finalize`。通过 `NativeFinalizerChain` 至多自动调用一次该方法，随后重新扫描根。对象复活则保留存储，最终回收时不重复调用。
- 对于确认不可达且已完整构造的对象，descriptor 的 `_destroy` 调用一次 `~T() = default`。由 C++ 从成员和基类推导析构函数的异常规范，生成头检查 `std::is_nothrow_destructible_v<T>`。显式指定 `noexcept` 可能掩盖可抛异常的基类析构函数。C++ 先逆序销毁成员，再销毁基类，最后由 GC 释放存储。析构函数不能调用 PHP 方法。

### 4.3 异常转换

编译器为从 TypePHP 进入外部构造函数、方法和 `__destruct()` 的调用生成异常适配代码。普通 Native stub 的方法在进入现有 PHP 构造失败处理或 finalizer 链之前完成异常转换。C++ Native Class 的构造适配器包住完整的 `nativeConstructObject<T>()` 调用，确保成员初始化异常也先完成清理。生成的 PHP `catch` 匹配 `zend_object *`，直接让 C++ 异常穿过它会跳过 PHP 的异常处理路径。

| 边界捕获的异常，按匹配顺序 | 处理 |
|---|---|
| PHPX / Zend 异常 | 保留原异常对象并重新抛出。 |
| `std::bad_alloc` | 进入运行时统一的内存耗尽路径，避免在转换时再次分配。 |
| 其他 `std::exception` | 将 `what()` 消息复制到 PHP `RuntimeException`，经 PHPX 抛出。 |
| 未知 C++ 异常 | 报告类名、方法名和调用位置，终止当前执行，禁止返回伪造的成功值。 |

可传播的 PHP 异常遵守现有 `catch`、`finally` 和 finalizer 异常链规则。致命错误路径不承诺执行 PHP 清理代码。启用 `PHPX_NO_EXCEPTION` 的目标不能依赖 C++ 捕获逻辑。若后端无法实现上述契约，应在编译期明确诊断。

## 5. 常量默认值

本节规定 C++ Native Class 如何生成默认值。普通 Native stub 仍使用现有 Native 属性初始化语义。

### 5.1 保留数组语法

使用 `ConstantExpressionValidator` 验证常量表达式。直接遍历 `Expr\Array_`，先记录每一项的显式键、键类型、顺序和源码位置，再对键及标量叶子复用 `NativeGlobalTypeResolver` 的常量求值规则。不得先求值成 PHP 数组，否则数字字符串键会转成整数，重复键会被覆盖。变量、函数调用、引用和展开均拒绝。

- 序列和构造参数要求无键列表或从 0 开始的连续显式整数键，不能混用两种写法。`[10, 20]` 与 `[0 => 10, 1 => 20]` 均为合法序列。
- 映射要求每项都有显式键，所有键必须同为 `int` 或同为 `string`，并与目标键类型匹配。`["0" => 10]` 保留字符串键。拒绝重复键、混合键和 `[1, "a" => 2]`。诊断标出冲突项的位置。
- 先根据目标类型区分序列与映射，再递归检查嵌套元素。`[0 => 10]` 用于整数键映射时保留键。自定义类型无法识别为映射时拒绝带键数组，不猜测 C++ 构造重载。

### 5.2 生成初始化器

| 目标 | stub 默认值 | 生成规则 |
|---|---|---|
| 标量或字符串 | `100`、`"hello"` | `T field = literal;`。已知数值类型在编译期检查取值范围。 |
| `std::vector`、`std::list`、`std::deque`、`std::set` | `[1, 2]` | `T field{1, 2};` |
| `std::array<T, N>` | `[1, 3, 5]` | 列表必须恰有 N 项。 生成 `{{1, 3, 5}}`，内层括号初始化底层数组，支持嵌套数组。 |
| `std::map`、`std::unordered_map` | `["a" => [1, 2]]` | `T field{{"a", {1, 2}}};` |
| 普通 C++ 类或聚合 | `[0, "", 0.0]` | `T field{0, "", 0.0};` |
| 可变长容器或普通类 | `[]` | `T field{};`，表示值初始化。 |
| 智能指针 | 省略 | 默认空指针，非空值由外部构造函数初始化。 |

已知标量省略默认值时生成 `T field{};`。其他无默认值的字段声明为 `T field;`，开发者必须为不能默认构造的成员及隐藏标量别名提供显式初始化。字符串按字节转义引号、反斜杠、控制字符和非 ASCII 字节，避免相邻转义串歧义。包含内嵌 NUL 时对 `std::string` 和 `php::Str` 使用显式长度，例如 `std::string("a\000b", 3)`。无法保留长度的目标报错。

数组统一使用花括号。C++ 负责 `std::initializer_list` 优先级、重载决议和窄化诊断。需要圆括号构造时省略 stub 默认值，在 `.cc` 的成员初始化列表中指定。成员初始化列表覆盖类内默认值。普通 PHP 属性的常量默认值也写入头文件，不能依赖源文件私有字面量表。禁止再生成或调用 `typephp_native_initialize_fields__()`，避免对已构造的成员二次赋值。

## 6. 代码生成与构建

### 6.1 普通 Native stub 只生成头文件

每个类只输出 `<cpp_class_name>.h`。头文件包含完整类定义、属性布局和方法声明。TPC 不为该类生成 `.cpp`、`.cc` 或 `.gc.cc`，也不为 stub 的空方法生成占位实现。开发者将实现文件加入构建，缺失或重复的方法定义由链接器诊断。

为保留普通 Native 语义，编译器自有的初始化、追踪、销毁和虚分派辅助函数在头文件中使用 `inline` 定义。descriptor 使用 C++17 的 `inline` 变量，保持外部链接。多个翻译单元包含同一个头时必须共享同一 descriptor 地址，不能用每个文件独立的 `static` 副本。

### 6.2 C++ Native Class

| 文件 | 生成者 | 职责 |
|---|---|---|
| `php_cppnativeclass.h` | 编译器 | 完整布局、方法声明、类内默认值、删除复制与移动、默认析构、类型检查、GC 符号声明。 |
| `php_cppnativeclass.gc.cc` | 编译器 | 包含专用头，唯一定义 descriptor、`__gc_trace`、`_destroy` 和可选 finalizer 辅助函数。 |
| `cpp-class.cc` | 开发者 | 包含专用头，定义构造函数、业务方法和可选的 `__destruct()`。 |

`Preprocessor` 目前将 stub 排除在 `$sortedFiles` 之外，`Translator::genStubWrappers()` 也跳过 Native Class。保留这两条规则。预处理完成后从符号表收集两类 Native stub，按完全限定类名去重，在编译任何依赖它们的源文件前生成各自的头文件。仅为 C++ Native Class 生成额外的 GC 翻译单元。将每个 `.gc.cc` 恰好一次加入目标的编译和链接输入。此类的多个调用方只引用 descriptor 声明。两类 stub 都不生成 Zend 包装函数。

### 6.3 编译器改动

- 在 `CompileTimeAttributeRegistry` 和 `src/polyfills.php` 注册属性并更新注册表测试。`Preprocessor` 在发现和预处理阶段统一识别类，分别记录方法是否由外部实现、解析后的 C++ 基类名、类是否含 opaque 字段，以及 `PropertyDef` 的 `cxxType` 和默认值 AST。仅对合法 opaque 字段放宽 PHP 类型要求，保留 `NativePropertyTypeLowering` 的普通定宽字段规则。
- `NativeClassSupportTrait` 分离布局、方法声明和 GC 定义的生成。`Translator` 将专用文件加入构建图，在调用处生成异常适配代码。`PropertyAccessTrait`、`AssignOpTrait` 与 `CompilerBase` 复用同一 opaque 访问检查。
- 增量构建跟踪 stub、C++ 基类及其头文件、字段顺序与类型、常量默认值、方法 ABI、生成器版本、编译选项及直接和传递依赖头。布局或 ABI 变化时重编所有受影响的翻译单元，包括外部 `.cpp`、`.cc` 和适用的 `.gc.cc`。仅修改方法实现时复用未变的调用方。稳定文件名不能代替缓存失效检查。

### 6.4 接入顺序与当前进度

1. [NativeStubDeclaration](../../src/NativeClass/NativeStubDeclaration.php) 在 PHP 名称解析后读取 `#[CxxInclude]`、`#[CxxExtends]` 和 `#[CxxType]`。预处理器保存字段与基类元数据，并在检查继承关系前设置隐式 `final`。[声明测试](../../phpunit/src/NativeClass/NativeStubDeclarationTest.php) 覆盖分类和非法声明。
2. 生成器为两类 stub 输出独立头文件，为 C++ Native Class 额外生成 `.gc.cc`。[编译测试](../../phpunit/src/NativeClass/NativeStubCompilationTest.php) 检查默认值、直接调用和非法访问。[混合项目](../../phpunit/code/incremental-declarations/cxx-native) 覆盖模板基类、容器、克隆和异常路径。
3. Windows 上已验证混合项目链接、异常转换、构造失败、对象复活、资源释放顺序和传递依赖头变更后的增量链接。混合项目在运行时检查清理顺序。跨平台构建仍需验收。Native 枚举规则保持不变。

## 7. 验收与后续范围

一期验收应同时覆盖生成代码、编译失败诊断和实际运行。

| 场景 | 验收结果 |
|---|---|
| 普通 Native stub | `NativeCounter` 仅生成 `php_nativecounter.h`，与 `counter.cpp` 链接后验证初值和 `add(3)`。两个调用方看到同一 descriptor 地址，普通克隆行为不变。 |
| 混合 stub | 同一文件声明两类 Native Class，仅 C++ Native Class 产生 `.gc.cc`，两类均不产生空方法实现。 |
| 含 opaque 字段的示例与跨文件调用 | 两个 PHP 源文件使用同一个 stub，链接一个 descriptor。`run(42)` 返回 `"42"`，通过别名修改 `$count` 后原对象可见。 |
| 隐式 final | 分别验证只有 `#[CxxExtends]`、只有 `#[CxxType]` 和两者都有的类。显式与省略 `final` 生成相同的 C++ 类声明，PHP 子类在两种文件顺序下都报错。 |
| C++ 基类 | 验证模板基类、受保护方法、纯虚函数匹配、基类构造失败和析构顺序。拒绝 PHP 继承、多个基类、直接访问未声明的基类成员和不完整的纯虚实现。 |
| opaque 字段访问与类型 | 拒绝静态 opaque 字段、名称冲突和 PHP 读写。C++ 编译拒绝指针别名、引用、可抛析构和复制移动。 |
| 构造失败 | 负容量和成员构造抛错均可由 PHP 捕获，`finally` 执行一次。已构造成员逆序释放，`__destruct()` 不执行。 |
| 方法与回收 | 验证异常转换、容器根、跨 GC 存活、复活后只执行一次 finalizer，以及最终 RAII 资源各释放一次。 |
| 默认值与增量构建 | 检查字符串键、重复键、嵌套数组、内嵌 NUL 和窄化错误。修改依赖头或字段布局后不得链接旧对象文件。 |

二期再评估 PHP 侧 Native 继承、接口、Trait、显式构造表达式和库 ABI 发布。C++ 多继承与虚继承不在一期范围内。

## 8. 相关文档

- [Native Class Object 设计](NATIVE_CLASS_OBJECT.md)
- [混合 C++/PHP](MIXED_CPP_PHP.md)
- [AOT 与 PHP 不兼容特性清单](INCOMPATIBLE_PHP_FEATURES.md)
