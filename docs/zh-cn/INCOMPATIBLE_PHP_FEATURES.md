# AOT 与 PHP 不兼容特性清单

本文档只记录当前 AOT 编译器与标准 PHP 不兼容或受限的关键特性。

## 程序结构

- 全局作用域不允许可执行语句；只允许声明、`use`、`declare`、常量定义等静态结构。
- 函数和方法内部不允许声明函数。
- 函数和方法内部不允许声明具名类。
- 二进制模式必须定义全局 `main()`。
- `main()` 只允许无参数，或 `(int $argc, array $argv)`。
- `main()` 必须返回 `void`。

## 声明与类型

- 字符串是不可变的值。可以读取字节，但禁止修改字符串下标或对其取引用。需要写入时请使用[可写缓冲区](BUFFER.md)。
- [内置泛型](GENERICS.md)仅供 TypePHP AOT 源文件使用。直接交给 ZendVM 或 OPcache 的文件不能使用泛型语法。仅支持六种内置容器、`std::func` 和对应的转换关键词方法，禁止泛型嵌套和用户自定义泛型。
- 不支持可变变量 `$$var`。
- 暂不支持 PHP 8.5 `#[NoDiscard]`。
- 支持 PHP 8.5 `(void)` 显式丢弃语句；操作数仍会求值并保留副作用，不能在赋值、返回、参数或条件等值上下文中使用。
- 枚举项是单例，不能克隆。编译器能确定目标是枚举项时，直接报编译错误。例如 `clone Suit::Hearts`。如果目标的具体类型只能在运行时确定，克隆枚举项会抛出 `Error`。
- PHP 8.5 `clone()` / clone-with 依赖实际链接的 `libphp` 版本不低于 8.5。公开、动态、private/protected/readonly 和 property hook 属性，以及调用顺序、错误传播和 callable 路径均有 PHPT 覆盖。
- PHP 8.4 property hooks 会编译为 AOT getter/setter，并注册对应的 Zend hook 元数据；直接属性读写、Reflection 和对象遍历均受支持。当前不支持对 hook 属性取引用。
- Interface property hook 暂不支持为 `set` 显式声明参数；应使用隐式的 setter value 参数。
- PHP 8.4 Reflection Lazy Object 不能用于 TypePHP AOT 类。AOT 类以 persistent internal class 注册，而 Zend 的 `zend_object_make_lazy()` 明确拒绝 internal class；运行时动态加载的 ZendPHP user class 不受此限制。
- 支持 `private(set)` 与 `protected(set)` 非对称属性可见性，包括 constructor property promotion；Zend-backed 对象通过 PHP 8.4+ 类级 object handler 执行作用域检查，并保留 promoted/set visibility/implicit final 反射标志；Native 对象通过编译期访问检查执行同等作用域规则。
- 支持 final constructor property promotion，但 TypePHP 要求同时显式声明 `public`、`protected` 或 `private`；不接受 PHP 8.5 的 `final int $value` 隐式 public promotion 写法。该语法作为 TypePHP 扩展不受所链接 `libphp` 的源码语法版本限制，使用 PHP 8.4 `libphp.so` 时仍然可用。
- TypePHP 禁止在全局或命名空间常量声明上使用 attributes；PHP 8.5 global constant attributes 不在支持范围内。class constant attributes 不受此限制。
- `.stub.php` 中的 `#[Native]` 类由 TPC 生成对象布局，由外部 C++ 实现方法。带 `#[CxxExtends]` 或 `#[CxxType]` 的类隐式为 `final`，禁止 PHP 继承和克隆。详见 [C++ Native Class](CXX_NATIVE_CLASS.md)。
- 不支持闭包或箭头函数按引用返回。
- 暂不支持 PHP 8.5 在全局常量、类常量、参数默认值或属性默认值中使用 `static function`；初始化表达式内嵌套的闭包同样会在编译期被拒绝。
- `__construct()` 不允许返回值。
- 参数默认值不允许出现在必填参数之前（`PHP`允许，但会直接丢弃此默认参数）。
- 已知编译期签名的普通函数和方法支持引用可变参数 `&...$args`，包括直接参数、命名参数和参数展开；动态 Closure 暂不支持声明引用可变参数。
- 联合类型、交叉类型、`nullable` 类型仍以 `mixed/any` 作为 C++ 表示，但静态阶段会利用已知表达式类型提前拒绝确定不兼容的参数、返回值和属性赋值；动态值仍保留运行时 type check。
- 局部变量类型固定后，给它赋一个已知类型不兼容的值会导致编译错误。赋值来源为 `var` 时，编译器会发出警告并继续编译。
  例如，先写 `$rows = []`，再把返回类型为 `?array` 的函数结果赋给 `$rows`，返回的 `null` 会变成空数组。
  需要区分这两种结果时，请用新变量接收返回值，或一开始就用 `$rows = null` 初始化。

## declare

- 不支持 `declare(ticks=...)`。
- `declare(encoding=...)` 只允许 `UTF-8`。
- TypePHP 始终使用严格类型。`declare(strict_types=1)` 可兼容接受但没有作用；`strict_types=0` 会被拒绝。
- 不支持其他 `declare` 指令。

## 调用与引用

- `exit(message: $value)` 可作为 TypePHP named-argument 扩展使用；它与位置参数 `exit($value)` 进入同一退出路径。
- TypePHP 按静态签名校验参数：不允许缺少必填参数，非 variadic 函数不接受声明范围之外的额外参数；`func_get_args()` 不会隐式放宽签名。有默认值的可选参数允许省略，并在调用边界补齐默认值。现代 PHP 同样不允许缺少必填参数。
- 参数反射按静态形参存储工作，属于有意的语言规则（Intentional Rule）：
  - AOT 函数体不额外保存参数是实际传入还是由默认值补齐，也不额外保存调用前的原始实参数量。
  - `func_num_args()` 按固定形参数量及 variadic 数组元素数量计数；`func_get_args()` 包含固定形参的当前值（包括补齐的默认值），并合入 variadic 数组。收集到 variadic 数组中的未知命名参数也会参与计数和返回列表，不复刻 PHP 排除这些参数的行为。
  - `func_get_arg()` 只接受字面量整数索引，读取对应的固定形参或 variadic 数组元素，不支持运行时索引表达式。
  - 不为兼容 PHP 参数反射增加实参数量或来源追踪、隐藏参数、动态运行时插桩或 Zend 调用帧仿真；这些差异不属于待实现或待修复功能。

  例如，`function inspect(int $a, int $b = 20): array { return [func_num_args(), func_get_args()]; }` 调用 `inspect(1)` 时，TypePHP 返回 `[2, [1, 20]]`，PHP 返回 `[1, [1]]`。

  以上规则适用于 AOT 编译代码。由 ZendVM 执行的独立 PHP 代码遵循对应 PHP 运行时的参数规则，但不会因此获得 AOT 调用者的参数或局部变量上下文。
- 已知签名的普通函数、普通方法和 native 直调支持引用参数及写回；不要把编译器内部跨 Trait 动态分派的限制误写成“TypePHP 不支持引用参数”。
- 闭包和箭头函数支持固定引用参数。Closure 调用属于动态分派，调用方仍须通过 `std::ref()` / `toRef()` 显式标记引用参数；由 Zend 发起 callback 时则会自动使用编译器生成的 Closure arginfo。
- 普通 Zend-backed 类的静态属性支持引用赋值，包括动态类表达式、动态属性名和 late static binding；引用仍受属性类型及可见性规则约束。Native Class 的静态成员限制见其对象模型文档。
- AOT 代码不支持直接调用 `extract()`、`get_defined_vars()` 来读写局部变量。`compact()` 支持字面量字符串及递归嵌套的名称数组字面量，例如 `compact(['a', ['b']])`；字面量整数、负整数及字符串 key 按数组覆盖和顺序规则在编译期处理。不支持运行时变量名或数组表达式、动态 key、引用元素及 unpack；未定义变量会在编译期报错。独立 ZendVM 代码可以使用这些函数操作其自身变量，不会因此获得 AOT 调用者的局部变量上下文。
- 动态调用、闭包调用等编译期无法确定参数签名的调用，必须显式使用 `std::ref()` 或等价关键词方法 `toRef()`；变量方法名与可空变量方法名调用同样适用。这是已确认的语言设计约束，不推进运行时自动识别，见[强类型原生引用设计](TYPED_NATIVE_REFERENCE_DESIGN.md#已确认的引用参数规则2026-10-13)。
- `std::ref()` / `toRef()` 只接受变量、数组元素或对象属性。
- 固定 `int`、`float`、`bool`、`string`、`array` 局部变量支持受限的原生引用模型。
  `$alias =& $value` 这类函数顶层的一次性绑定会生成 C++ `T&`；静态可解析的 TypePHP
  调用中，精确的 `int/string/float/bool/array &$arg` 同样直接传递 `T&`，不装箱也不
  创建 Zend reference。由于 C++ 引用不能改绑或逃逸，条件/循环内首次绑定、重新绑定、
  `unset`、按引用返回局部变量，以及把引用保存到属性、数组或全局槽位均会在编译期拒绝。
  Closure 的 `use (&$value)` 是一个显式退化边界：编译器会在解析函数体前发现捕获，并从
  第一次赋值开始把该局部变量保存为 `php::Var`，使逃逸闭包能够持有正常的 Zend reference。
  强类型参数保持原调用 ABI，并在函数入口复制到同名的 `php::Var` 本地槽位。
- 动态函数、动态方法和 Closure 调用仍须显式使用 `std::ref()` / `toRef()`。TypePHP
  为本次调用建立 Zend reference，返回时校验类型并写回；动态代码若把临时引用保留到
  调用之外会得到明确错误。需要完整 PHP 引用身份时，应以 `std::any()` 初始化局部变量，
  继续使用既有 `php::Var` / `php::Ref` 动态路径。
- 普通 object、resource/stream 和高精度局部变量在被 Closure 按引用捕获时同样退化为
  `php::Var`。Native object 和 `std` 容器不能安全丢弃其编译期存储布局，仍禁止这种捕获；
  Typed Property 仍可取引用，Zend 会附加属性 type source；PHP 数组元素仍是可取引用的
  动态槽位。
- 带 unpack 且尾部追加 named arguments 的调用会退化为动态调用，不能使用 native call。

## 对象模型

- `bin` 和 `ext` 模式下，需要重写方法的子类应与基类一起编译。`lib` 模式允许单独编译的 TypePHP 使用方通过配套 stub 重写导出类中允许重写的方法，详见[类继承规则](CLASS_INHERITANCE.md#方法分派与去虚化)。
- `toInt()`、`toString()`、`toArray()` 等保留关键词方法先于普通对象方法解析；例外：由 TypePHP 编译的 class 若以与关键词完全一致的签名（public、非 static、无参数、返回类型完全一致且不可为 nullable）声明了 `toInt/toFloat/toString/toBool/toArray`，则调用该类自己的方法；其他签名一律编译报错。
- `toAny()` 和 `toRef()` 是不可覆盖的 TypePHP 关键词方法，普通 class-like 声明不得定义同名方法；`toInt/toFloat/toString/toBool/toArray` 允许 class 自行实现，但签名必须与关键词完全一致（方法名按 PHP 规则大小写不敏感）。Native class 仅可显式定义返回 `mixed/any` 的 `toAny()` 转换方法，不提供隐式转换；Native class 不支持 `toRef()`。
- 固定值类型属性未显式初始化时使用类型零值，不保留 ZendPHP 的完整 uninitialized 状态；因此 `??` 等依赖 uninitialized 状态的表达式可能不同。
- 禁止子类用同名 `private` 属性隐藏父类私有属性；`public` / `protected` 同名声明视为同一个继承 property slot，仍须满足类型、可见性和 `readonly` 兼容性要求。
- typed property 的动态写入路径仍执行 strict type check；右值类型在编译期无法确定时会保留运行时检查，而不会退化为 Zend 弱类型标量转换。
- Native Class 使用独立的固定布局对象模型，不能被当作普通 Zend Object、PHP array key/value 或任意 `mixed` 值使用，并限制动态成员、引用、static/readonly 成员及部分操作符。完整边界参见 [Native Class Object 设计](NATIVE_CLASS_OBJECT.md)。

## 表达式与控制流

- 静态类型明确为 `array` 时，PHP 不支持的算术、位运算及其复合赋值会在编译阶段报错，
  包括 `array + int/float/bool/string/null/resource/object`、`array * array` 等。
  `array + array` 与 `array += array` 使用 PHP 并集规则：保留原有键和顺序，重复键采用左侧值。
- native `int`/`float` 的算术（运算符及 `div()`/`mod()` 等通用方法）使用 C++ 语义：
  整数除零/取模零触发 SIGFPE，有符号溢出不会提升为 float，float 除零得到 `inf`/`nan`
  而不是抛出 `DivisionByZeroError`。需要 PHP 语义时请使用 `var int` / `var float`。
  `array + mixed` 等可能合法的组合仍在运行时检查；数组比较和逻辑运算不受此限制。
- 动态维度写入使用 PHPX 的 array/object 抽象。当 key 表达式、
  `ArrayAccess` 回调或右值在读写阶段之间重新绑定 container/key 时，不承诺
  复刻 ZendVM 的全部行为。不支持的标量 container 会抛出稳定、统一的 PHPX
  错误，而不是复刻 Zend 的全部转换、废弃警告和诊断细节。
- TypePHP 明确将 null 数组 key 视为追加操作，而不是转换为空字符串 key。
- `match` 的 arm condition 支持嵌套 `match`；条件按源顺序惰性求值，匹配后跳过后续条件，比较仍使用 PHP 严格相等语义。
- `foreach` by reference 的 value 只能是变量。
- `foreach` list destructuring 不支持按引用绑定元素。
- 非 `int/bool` lowering 路径中的非空 `switch` case 必须以 `return`、`break`、`continue`、`exit` 或 `throw` 结束；不要依赖 PHP 的隐式 case fallthrough。当前 `int/bool` native switch 路径仍可保留 C++ fallthrough，因此项目代码应统一显式终止每个非空 case。
- `std::vector`、`std::map`、`std::orderedMap` 在 `foreach` 期间禁止追加、插入、`unset()` 或整体替换；已有元素的非结构性更新仍可使用赋值运算符完成。
- 固定 native typed object property 不允许按 PHP 未初始化语义自由 `unset()`。
- native 类型变量执行 `unset()` 不会产生标准 PHP 的变量删除语义。

## 运行时动态能力

- **绝对禁止在运行期调用 `zend_disable_functions()`。** `bin` 和 `ext` 使用相同的模块级函数缓存。PHP 启动配置和 FPM 工作进程初始化可以设置 `disable_functions`。进入请求处理阶段后，扩展和宿主不得调用该 API，也不得通过 FastCGI 按请求下发禁用列表。
- Zend 删除函数表项时可能释放对应的 `zend_function`，使已经缓存的指针失效，后续调用可能导致进程崩溃。TypePHP 不会动态拦截该 API，也不提供运行时关闭缓存的开关。要修改禁用列表，请更新启动配置并重启相关进程。Swoole 在原函数对象上切换 `handler` 不会删除函数表项。

- 含数组类常量或 enum case AST 类常量的 TypePHP 扩展必须通过 `php.ini` 加载，不支持 `dl()` 临时加载。这些常量使用 Zend 的请求级常量表，在 ZTS 并发请求间隔离；持久占位 AST 必须先由模块 `MSHUTDOWN` 释放，临时模块的销毁顺序无法满足此要求。bin 模式不受此加载限制。

- `eval()`、`include`、`include_once`、`require` 和 `require_once` 仅支持执行独立 PHP 代码，不提供标准 PHP 的调用者上下文捕获语义。动态代码不能依赖 TypePHP 调用者的 `$this`、类或命名空间作用域、可见性权限、局部变量、参数、引用绑定、调用栈或其他 AOT 执行状态；不保证从动态代码反向访问或修改这些状态。
- 编译器不向动态代码导出或同步局部变量及参数，不为其建立、保留或模拟 Zend 调用帧，也不会仅因方法含有上述构造就放弃 native call、去虚化或属性提升优化。偶然可见的 Zend 上下文不属于兼容性承诺。
- 在 TypePHP 侧构造代码字符串或文件路径，以及接收动态代码的返回值，仍按普通表达式求值。独立代码可以使用自身定义的变量、函数和类以及可用的 PHP 内置能力；请通过显式返回值传递计算结果，不依赖共享 `$GLOBALS`、隐式变量导入或作用域传播。代码或路径表达式的副作用、动态代码的输出和异常仍保留正常求值顺序。
- 此限制针对运行时源码执行，不取消普通动态调用、显式 callback 或 Zend 对象互操作所需的类型、引用、可见性和生命周期保护。
- 静态代码与动态代码之间唯一推荐的互操作方式是：动态脚本返回 `static closure`，由 TypePHP 代码显式传参调用。脚本不能从 TypePHP 执行环境捕获变量，闭包也不能依赖调用者的 `$this`、词法作用域或调用栈；闭包可以使用自己的参数和动态脚本自身定义的数据。不要通过 `$GLOBALS`、调用者变量名、`self`、`parent`、`static` 或可见性上下文建立隐式通道。例如：

  ```php
  $operation = eval('return static function (int $value): int { return $value + 1; };');
  echo $operation(41); // 42：显式传参

  $operation = require __DIR__ . '/operation.php';
  echo $operation(41);
  ```

  `operation.php` 的内容：

  ```php
  <?php
  return static function (int $value): int { return $value + 1; };
  ```

- 普通 Zend 对象和动态类表达式支持运行时 `::class` 与 class constant lookup，运行时 `static::class` 支持 late static binding；Native Class 仍要求相关类目标能够在编译期确定。`static::class` 不能用于要求编译期常量类名的位置，这是 PHP 本身也有的限制。
- `__CLASS__` 只允许在 `class` 定义的代码段中使用（`PHP`允许，返回空字符串）。
- `__TRAIT__` 只允许在 `trait` 定义的代码段中使用（`PHP`允许，返回空字符串）。
- 动态属性链、动态类名、动态函数名和动态回调会统一走 Zend runtime fallback，不保证 native 优化；动态调用的引用参数仍需显式使用 `std::ref()` 或 `toRef()`。
- 不支持 `Closure::bind()`、`Closure::bindTo()` 和 `Closure::call()`；闭包不能在 AOT 代码中重新绑定对象或 class scope。
- 所有源文件必须是 `UTF-8` 编码。

## Generator

TypePHP generator 使用 `Std\FiberGenerator` 而不是 Zend `Generator`，因此不能依赖 `instanceof Generator`、`ReflectionGenerator`、Zend Generator 的内部对象布局或完全相同的异常栈。Generator 不支持按引用返回、by-reference yield、按引用 `foreach`、引用参数或 variadic 参数；WASI target 暂不支持 Fiber 和 Generator。完整边界参见 [Generator](YIELD_GENERATOR.md)。
