# TypePHP change log

## 0.12.0

- **Breaking change**. `std::writeBuffer(int $capacity = 0)` creates a `Std\WriteBuffer` that grows automatically. `std::readBuffer($str)` creates a `Std\ReadBuffer`. Use `seek()` and sequential reads or writes in place of indexing. Use the global `Bin` enum for binary formats, including signed and unsigned 24-bit and 48-bit integers. Generators return `Std\FiberGenerator`. The old global class names have no aliases. Rebuild with PHPX v2.11.0.
- Buffer `readBigInt()` and `writeBigInt()` preserve the full UInt64 range and support signed and unsigned 128-bit fields.
- Buffer numeric methods now accept `Float16`, `BFloat16`, `VLQ` and unsigned packed BCD fields of 1–8 bytes.
- All six [Std containers](docs/en/STD_CONTAINERS.md) support `count()`, `isEmpty()`, `keyExists()`, `contains()`, `getOrDefault()` and `copy()`. Vector adds `push()`, `pop()`, `resize()` and `capacity()`. Vector and fixed Array share `first()`, `last()` and `fill()`. Vector, Map and OrderedMap support `insert()` and `remove()`. Map and OrderedMap return typed vectors from `keys()` and `values()`.
- Vector, fixed Array, Map and OrderedMap share storage on assignment. Reassigning or unsetting a local variable leaves its aliases intact. Calling `clear()` affects all aliases.
- Vector, one-dimensional Array, Map and OrderedMap support typed `filter()`, `map()` and `reduce()` callbacks. Use `jsonEncode()` on native objects and typed vectors, arrays and maps to encode them directly.
- Use `std::thread()` to run a closure on a worker thread in an Embed binary. The target needs PHP ZTS and Swoole 6.3.x (at least 6.3.2) built with thread support.
- Opt into file-level tree shaking with `--tree-shaking` for regular `bin` + `embed` builds. Review the retained files with `--dry` before linking.
- Apply `#[Native]` to named functions and call static methods on native classes. C++ implementations can use generated stub headers, external bases and opaque fields. Native object container arguments share storage. Returning a container gives the caller independent storage while retaining object identity.
- Native object signatures enforce nullability across PHP and C++ calls. Use `?Item` to permit null. Native fields support `uint64`, and C++ Std containers accept fixed-width integer keys and numeric elements. Compound arithmetic on fixed-width integers uses signed `int` before conversion back to storage.
- Library calls respect overrides in separately compiled TypePHP consumers. Rebuild and distribute the library with its matching stub.
- Use `--stack-size 32M` to reserve stack space for a Windows executable. The Windows compiler itself now reserves 32 MiB (#223).
- Fixed array capacity prediction for nullable inputs in the self-hosted compiler. Assigning a `var` to a local with a fixed type now emits a compiler warning (#224).
- Optimized repeated property and array lookups in `foreach`, integer reductions and string operations. Fixed reference write-back for array elements and string operations.
- The release workflow now packages the four [tpi installer](docs/en/TPI_INSTALLER.md) binaries and includes them in `SHA256SUMS`. When upgrading from source with `tpi`, choose a fresh installation directory to avoid reusing older builds or cached archives.

## 0.12.0（中文）

- **不兼容变更**。`std::writeBuffer(int $capacity = 0)` 创建可自动扩容的 `Std\WriteBuffer`，`std::readBuffer($str)` 创建 `Std\ReadBuffer`。下标访问改用 `seek()` 和顺序读写。二进制格式使用全局编译期枚举 `Bin`，新增 24 位和 48 位有符号、无符号整数。生成器返回 `Std\FiberGenerator`，旧全局类名不再提供别名。请使用 PHPX v2.11.0 重新构建，详见[缓冲区迁移说明](docs/zh-cn/BUFFER.md)。
- Buffer 新增 `readBigInt()` 和 `writeBigInt()`，支持完整的 UInt64 数值范围以及有符号、无符号 128 位字段。
- Buffer 数值读写支持 `Float16`、`BFloat16`、`VLQ` 和 1 至 8 字节无符号压缩 BCD。
- 六种 [Std 容器](docs/zh-cn/STD_CONTAINERS.md)均支持 `count()`、`isEmpty()`、`keyExists()`、`contains()`、`getOrDefault()` 和 `copy()`。Vector 新增 `push()`、`pop()`、`resize()` 和 `capacity()`，与定长 Array 共用 `first()`、`last()` 和 `fill()`。Vector、Map 和 OrderedMap 支持 `insert()` 和 `remove()`。Map 和 OrderedMap 的 `keys()`、`values()` 返回强类型 Vector。
- Vector、定长 Array、Map 和 OrderedMap 赋值后共享存储。重新赋值或 `unset()` 只改变当前局部变量的绑定，调用 `clear()` 则会影响所有共享该容器的变量。
- Vector、一维 Array、Map 和 OrderedMap 支持带类型检查的 `filter()`、`map()` 和 `reduce()`。原生对象、Vector、定长 Array、Map 和 OrderedMap 可以直接调用 `jsonEncode()`，省去中间 PHP 数组。
- Embed 可执行程序可通过 `std::thread()` 在工作线程中运行闭包。目标环境需要 PHP ZTS 和开启线程支持的 Swoole 6.3.x，最低版本为 6.3.2。
- 普通 `bin` + `embed` 构建可用 `--tree-shaking` 开启[文件级可达性裁剪](docs/zh-cn/FILE_LEVEL_TREE_SHAKING.md)。链接前可加 `--dry` 检查保留的文件。
- 具名函数可以使用 `#[Native]`，原生类支持静态方法。[C++ 原生类](docs/zh-cn/CXX_NATIVE_CLASS.md)支持生成的 stub 头文件、外部基类和不透明字段。原生对象容器传参时共享存储，返回时得到独立容器，元素仍保留对象身份。
- PHP 与 C++ 调用边界检查原生对象的可空性。允许空值时请声明 `?Item`。原生类字段支持 `uint64`，C++ Std 容器支持定宽整数键和定宽数值元素。定宽整数的复合运算先按有符号 `int` 计算，再转回存储类型。
- 库中调用可重写方法时会保留单独编译的 TypePHP 使用方提供的重写。升级后请重新构建并同时发布库和配套 stub。
- Windows 可执行文件可用 `--stack-size 32M` 设置预留栈空间。Windows 版编译器自身预留 32 MiB（#223）。
- 修复自举编译器处理可空输入时的数组容量预测错误。将 `var` 赋给类型已固定的局部变量时，编译器会发出警告（#224）。
- 优化 `foreach` 循环中重复的属性与数组查找、整数聚合及字符串操作。修复数组元素和字符串操作中的引用回写问题。
- 发布流程现在会打包四个平台的 [tpi 安装器](docs/zh-cn/TPI_INSTALLER.md)，并将其加入 `SHA256SUMS`。使用 `tpi` 从源码升级时，建议选择新的安装目录，避免复用旧版构建产物或源码缓存。

## 0.11.1

### Installer, Windows packages and generators

- The [v0.11.1 release](https://github.com/swoole/typephp/releases/tag/v0.11.1) provides `tpi` for Linux and macOS on x64 and ARM64. Asset lists vary by release. Check the digest of the matching installer.
- Windows packaging adds the tested Swoole extension and its DLL dependencies when producing toolkits.
- Eligible generators use a stackless state machine with Fiber fallback. Both implementations expose the same `FiberGenerator` interface.

### Native enums

Use `#[Native]` on pure or backed enums to pass cases by value in compiled code. Native enums and containers holding them cannot cross the Zend VM boundary. Pass `->name` or the backing `->value` to PHP. Ordinary enums retain their Zend behavior.

### Immutable strings and mutable buffers

- **Breaking change** — TypePHP strings are immutable values. Reading a byte with
  `$s[$i]` still works. Writing a byte, binding it by reference or modifying
  it through a compound assignment is forbidden. Known strings produce a compiler
  error. A write through a dynamic value holding a string throws `Error`.
  Reassignment and `.=` still replace the entire value.
- Use `std::buffer(string $str = '')` to create an instance of the global Zend
  class `buffer`. It supports byte indexing, `length()`, `capacity()`, `reserve()`,
  `resize()`, `clear()`, `read()`, `write()`, `append()` and string conversion.
  Buffer objects require the Zend runtime.
- `write(int $offset, string $data, ?int $length = null)` overwrites bytes starting
  at a non-negative offset. Omitting the length writes all the data. Invalid ranges
  throw `ValueError`. Growth fills any gap with zero bytes.
- Construction from a string, `toString()` and cloning share the underlying
  storage until a write. Assigning a buffer to another variable shares the object.
  Rebuild with the matching PHPX runtime.

## 0.11.1（中文）

### 安装器、Windows 工具包与生成器

- [v0.11.1 发布页](https://github.com/swoole/typephp/releases/tag/v0.11.1) 提供 Linux 和 macOS 的 x64 与 ARM64 版 `tpi`。不同版本的附件可能不同，请核对相应安装器的摘要。
- Windows 打包流程在生成工具包时加入经过测试的 Swoole 扩展及其依赖 DLL。
- 满足条件的生成器使用无栈状态机，其余使用 Fiber。两种实现都提供相同的 `FiberGenerator` 接口。

### 原生枚举

纯枚举和关联枚举可以添加 `#[Native]`，在 AOT 代码中按值传递。
原生枚举和保存它的容器都不能进入 ZendVM。调用 PHP 代码时，可以传递枚举的
`->name` 或关联值 `->value`。普通枚举的行为保持不变。详见[原生枚举](docs/zh-cn/NATIVE_ENUM.md)。

### 不可变字符串与可写缓冲区

- **不兼容变更**。`string` 是不可变值类型。仍可用 `$s[$i]` 读取字节，禁止下标赋值、
  复合写入和对字节取引用。已知字符串类型在编译时报错，动态值为字符串时写入会抛出
  `Error`。变量仍可重新赋值，也可以用 `.=` 拼接并替换整个字符串。
- 使用 `std::buffer(string $str = '')` 创建全局 Zend 类 `buffer` 的实例。支持按字节读写、
  批量覆盖、追加、预分配、调整长度、清空和转换为字符串。需要 Zend 运行时。
- `write(int $offset, string $data, ?int $length = null)` 从非负偏移开始覆盖。
  省略长度时写入全部数据，指定长度时写入前若干字节。范围无效时抛出 `ValueError`，
  扩展产生的空隙用零字节填充。
- 从字符串创建、调用 `toString()` 和克隆均共享底层存储，写入时分离。普通赋值共享同一个
  缓冲区对象。请使用配套的 PHPX 重新构建。详见[字符串与缓冲区](docs/zh-cn/BUFFER.md)。

## 0.11.0

### Breaking changes to container syntax

TypePHP now bundles its parser based on PHP-Parser 5.10.0. Use the new syntax in
AOT sources only. Files executed by Zend PHP or compiled by OPcache still require PHP syntax.

- Replace the six container factories and their parameter and property attributes with explicit
  generic types. For example, `std::vector(Type::Int)` becomes `std::vector<int>()`, and
  `#[StdVector(Type::Int)] box $v` becomes `std::vector<int> $v`. Initializers also require
  type arguments. Use `std::array<int, [3, 4]>` for three rows of four integers.
- Write `<` immediately after the built-in generic name. A space, line break or comment
  before `<` leaves the expression to PHP's comparison grammar.
- Named functions and methods can return matching generic containers and accept fixed callback
  signatures such as `std::func<(string): int>`. Mark reference parameters with `&`, as in
  `std::func<(int &, string): void>`. Ordinary Std container parameters and results
  share a Box. Typed PHP arrays (`std::list` and `std::dict`) retain copy-on-write.
- Local closures infer fixed signatures when the compiler can determine their types.
  Pass anonymous functions or arrow functions to `std::func` parameters and return them
  from named functions or methods. Wrap named callables explicitly in a closure.
  Recover a dynamic Closure with `$value->toStdFunc<(int): string>()`. PHPX checks
  the exact signature once at conversion. Rebuild PHPX and generated code together.
- All six container conversion methods now require generic type arguments. Replace
  `$box->toStdVector(Type::Int)` with `$box->toStdVector<int>()` and use
  `$rows->toStdList<User>()` for a list of objects. Reserve `Type::*` for compile-time attributes.
- Construct `std::array`, `std::vector`, `std::map` and `std::orderedMap` from checked PHP arrays
  or copy a matching container or Box. Use `$box->toStdVector<int>()` to share its vector
  and `std::vector<int>($box)` to copy it.
  Update the PHPX headers together with the compiler.
- Native classes support AOT-only static properties with request cleanup. Containers of Native
  Objects can live in local variables or Native static properties and pass by typed reference.

### Container operations and performance

- All six container types support `clear()`. Vector, Map and OrderedMap remove every entry.
  A fixed Array resets each element to its default value and keeps its dimensions.
  Variables sharing these containers see the change. List and Dict become empty and retain
  PHP array copy-on-write semantics.
- Vector and Map support `reserve($capacity)`. Pass the expected total number of elements
  for Vector or distinct keys for Map. The compiler also estimates Map capacity for common
  loops, including conditional writes and repeated passes over the same input.
- Map now uses Swiss Tables by default. Array imports validate keys and values and skip
  redundant key lookups. Map iteration order is unspecified. To use `std::unordered_map`,
  pass `-D PHPX_USE_SWISS_MAP=0` to `tpc`. Rebuild all code and extensions that share a
  Map with matching PHPX headers and the same setting.

### Asynchronous programs

Embed SAPI binaries support `$result = async call();` and `await $result;`. Waiting replaces
the Promise in that variable with the result. Use `std::chan()` for messages, `std::latch()`
for keyed results and `std::socket()` for coroutine I/O. The compiler adds a runtime dependency on
Swoole 6.3.0 or later and manages the event loop. An uncaught exception in a task terminates the process.
Use `async { ... }` for a task with its own scope and by-value captures. Launch tasks as statements
or assign them directly to simple variables. Calls snapshot operands in source order and reject
reference arguments. Multiple coroutines may await one Promise. Tasks cannot wait on themselves.
`Promise::wait()` returns the result without replacing the Promise. Promise and Latch waits
accept a timeout in seconds and throw `Std\TimeoutException` without canceling work.
`Promise::cancel()` interrupts cancellable I/O and raises `Std\CanceledException` inside the
target task. The task must handle it or the process exits. Promise, Channel, Latch, Socket
and Router reject cloning, serialization and unserialization.
`std::router()` creates a router with bundled FastRoute. Register routes first, then call
`$app->listen($address, $options)` to bind the HTTP server and run the event loop. Handlers and
middleware share `Std\Http\Request` and `Std\Http\Response`. Use `raw()` for driver-specific features.
Public async types and exceptions use the `Std\` namespace. On macOS, the single-process
async runtime enables kqueue before starting the first coroutine.

### Windows builds

- Select `clang-cl` with `--compiler clang-cl` or `cpp-compiler: clang-cl`. This backend
  uses the MSVC ABI and `link.exe` and supports incremental builds of C and C++ sources.

## 0.11.0（中文）

### 容器语法的不兼容变更

TypePHP 内置基于 PHP-Parser 5.10.0 的解析器。新语法仅用于 AOT 源文件。由 Zend PHP 执行或
OPcache 编译的文件仍须使用 PHP 语法。

- 移除六种容器工厂函数和对应的参数、属性类型注解，统一使用显式泛型。
  将 `std::vector(Type::Int)` 改为 `std::vector<int>()`，将 `#[StdVector(Type::Int)] box $v`
  改为 `std::vector<int> $v`。提供初始化列表时也必须写出类型。三行四列的定长数组写作 `std::array<int, [3, 4]>`。
- 具名函数和方法可以返回类型匹配的泛型容器，也可用 `std::func<(string): int>` 等签名声明回调参数。
  参数类型后加 `&` 表示按引用传递，例如 `std::func<(int &, string): void>`。
  普通 Std 容器传参和返回时共享 Box。`std::list` 和 `std::dict` 保留 PHP 数组的写时复制语义。
- 六种容器转换方法统一使用泛型。将 `$box->toStdVector(Type::Int)` 改为 `$box->toStdVector<int>()`。
  类名直接写在尖括号里，例如 `$rows->toStdList<User>()`。`Type::*` 仅用于编译期注解。
- `std::array`、`std::vector`、`std::map` 和 `std::orderedMap` 可校验并导入 PHP 数组，也可复制同型容器或 Box。
  `$box->toStdVector<int>()` 共享原向量，`std::vector<int>($box)` 创建副本。
  更新编译器时请同步更新 PHPX 头文件。
- Native Class 支持仅供 AOT 代码访问的静态属性，请求结束时清理。包含 Native Object 的容器可由局部变量或
  Native Class 静态属性持有，支持按强类型引用传参。

### 容器操作与性能

- 六种容器均支持 `clear()`。Vector、Map 和 OrderedMap 会清空所有元素。定长 Array 保留各维长度，
  将每个元素重置为默认值。共享这些容器的其他变量也会看到变化。List 和 Dict 清空后仍遵循 PHP 数组的写时复制规则。
- Vector 和 Map 支持 `reserve($capacity)` 预留容量。Vector 传入预计的元素总数，Map 传入预计的不同键总数。
  编译器也能为常见循环自动估算 Map 容量，包括按条件写入和多次遍历同一份数据的场景。
- Map 默认使用 Swiss Tables。从 PHP 数组导入时保留键和值的类型检查，省去重复查找。Map 的遍历顺序不固定。
  给 `tpc` 传入 `-D PHPX_USE_SWISS_MAP=0` 可切换到 `std::unordered_map`。
  共享 Map 的代码和扩展须使用相同版本的 PHPX 头文件和相同配置一起重新编译。

### 异步程序

使用 Embed SAPI 的 bin 程序支持 `$result = async call();` 和 `await $result;`。等待完成后，结果替换变量中的 Promise。
`std::chan()` 用于收发消息，`std::latch()` 按键收集结果，`std::socket()` 提供协程 I/O。
编译器自动声明 Swoole 扩展依赖并管理事件循环，运行时要求 Swoole 6.3.0 或更高版本。异步任务中未捕获的异常会终止进程。
`async { ... }` 代码块拥有独立作用域，按值捕获外部变量。可以单独启动任务，也可以直接赋给简单变量。
异步调用按书写顺序保存各操作数，不支持引用参数。多个协程可以等待同一个 Promise。任务不能等待自身。
`Promise::wait()` 直接返回结果并保留 Promise。Promise 和 Latch 的 `wait()` 均可指定超时秒数，超时抛出 `Std\TimeoutException`，任务继续运行。
`Promise::cancel()` 中断可取消的 I/O 等待，并在目标任务中抛出 `Std\CanceledException`。任务未捕获时进程退出。
Promise、Channel、Latch、Socket 和 Router 均禁止克隆、序列化及反序列化。
`std::router()` 创建使用内置 FastRoute 的路由器。先注册路由，再调用 `$app->listen($address, $options)` 绑定端口并运行 HTTP 服务。
中间件与处理器共享 `Std\Http\Request` 和
`Std\Http\Response`，通过 `raw()` 可获取驱动原始对象。
公开的异步类型和异常统一使用 `Std\` 命名空间。在 macOS 上，单进程异步运行时会在创建首个协程前启用 kqueue。

### Windows 构建

- 使用 `--compiler clang-cl` 或 `cpp-compiler: clang-cl` 选择 LLVM 的 clang-cl 驱动。
  该后端沿用 MSVC 的 ABI 和 `link.exe`，支持项目中 C 和 C++ 源文件的增量编译。

## 0.10.0

### Keyword methods can be implemented by classes (type contract fixed)

Starting with 0.10.0, method precedence changed: TypePHP-compiled classes, traits and interfaces may now declare `toInt()`,
`toFloat()`, `toString()`, `toBool()` and `toArray()`. Previously the keyword
methods were fully built in: a same-named method was silently ignored for
`toInt`/`toFloat`/`toString`/`toBool`, and only `toArray` was validated.

The contract can never change, because the type system depends on it (for
example `toArray()` is always `php::Array`). The declaration must be `public`,
non-static, take no parameters and return exactly the keyword's type, not
nullable and not by reference; otherwise compilation fails (this now also
covers interfaces and Native classes for all five names, and the check is
case-insensitive). When the receiver's static class declares such a method,
the call is an ordinary method call and takes precedence over the built-in
conversion. For `toString()` the order is `toString()`, `__toString()`, then
the default conversion.

For `mixed`/`any`/`object` receivers, `toInt`/`toFloat`/`toString`/`toBool` check at runtime (new phpx `typephp_keyword_to_*`): only an object whose class declares the method is dispatched to it, with its signature checked; every other value, including `null`, uses the direct Zend conversion. `php::toInt()` and casts such as `(int)$obj` are unchanged.

`php::toArray()` uses the same shared signature check. The names `toStream`, `toBigInt`, `toBigFloat`, `toDecimal`, `toObject`, `toStdList` and `toStdDict` can no longer be declared by ordinary classes (compile error; Native classes keep their explicit conversion methods). A class loaded at runtime that declares them is silently ignored by the dynamic path.

Extension methods (`MethodsFor`) are bound to the receiver's static class. If a compiled subclass declares a real method with the same name, the extension is still called (as before), but the compiler now emits a warning because this is easy to misread. Subclasses loaded at runtime are not detected.

Object extension calls now check the receiver at runtime (except `$this` and `new`): a null receiver throws PHP's `Call to a member function x() on null` Error instead of passing null to the extension.

String/stream/array methods whose PHP function may return `false` (`base64Decode`, `mbDetectEncoding`, `mbConvertEncoding`, `jsonEncode`, and the stream `write/read/stat/tell/getChar/getLine/getContents/copy/getSocketName/recvFrom/sendTo/getRecord`) now throw a `TypeError` instead of silently coercing `false` (new phpx `php::toExactString/Int/Array()`). `STREAM::enableCrypto()` now returns `var` (`true`, `false` or `0`) instead of a misleading `int`.

`int`/`float` `add/sub/mul/div/mod()`, `max()`, `min()`, `abs()` and (for `float`) `pow()` are now native: the result has the receiver's type (PHP's functions may return the other numeric type) and the argument must have that type (`float` also accepts `int`); `int` `abs(PHP_INT_MIN)` wraps like C++. A `var` argument is checked at runtime (new phpx `php::toExactInt/Float()`) and throws a `TypeError` instead of being coerced; strings are rejected at compile time. `jsonDecodeToObject()` throws a `TypeError` unless the decoded value is an object (new phpx `php::toExactObject()`).

`toAny`, `toRef` and `instanceOf` stay reserved as before. Code that already declared one of the five customizable names with a different signature must now match the keyword contract or rename the method.

---

## 0.8.0

### Breaking: native scalar storage is now the default

`use native_types` has been removed. Inferred `int`, `float`, and `bool`
locals now use `php::Int`, `php::Float`, and `php::Bool` by default. Their
storage type is fixed and the compiler never promotes one of these locals to
`php::Var` merely because a later operation needs dynamic PHP semantics.

Two explicit escape hatches remain:

- `use varint_types` is a file-level mode that stores inferred integer values
  in `php::Var`, preserving PHP's overflow-to-float, non-integral division,
  and other Zend integer arithmetic behavior. It does not box `float` or
  `bool` locals.
- `std::any($value)` erases the static type of that individual expression, so
  a variable initialized from it uses `php::Var` and may participate in PHP
  reference or dynamic-value operations.

For example, `$i = 100` is now permanently an integer local. Reusing `$i` as a
`foreach` key is rejected because PHP keys have type `int|string`; write
`$i = std::any(100)` or select `use varint_types` if this reuse is intentional.
Projects must remove `use native_types` and add the new compatibility mode only
to files that genuinely depend on Zend integer widening semantics.

Fixed `int`, `float`, `bool`, `string`, and `array` locals now use typed native
references. A stable local alias and an exact by-reference parameter on a
statically resolved TypePHP call lower directly to C++ `T&`; this path does not
box the value or allocate a Zend reference. Bindings must be unconditional,
one-time, function-local, and non-escaping. Rebinding, `unset`, reference
capture/return, and storing such a reference into PHP storage are rejected.

Fixed `int`, `float`, `bool`, `string`, and `array` Native Class properties can
now be passed directly to an exactly matching reference parameter on a
statically resolved call. This lowers to a call-scoped C++ `T&` while precisely
rooting the Native receiver. It does not enable general PHP references for the
field: `=&`, `std::ref()`, dynamic calls, and escaping reference forms remain
forbidden. Explicit `any` properties continue to use the dynamic Zend reference
model.

Dynamic calls and Closures retain the existing Zend reference path and require
explicit `std::ref()` / `toRef()`. A call-scoped bridge validates the value on
write-back and rejects an escaping temporary reference. Use `std::any()` for
unrestricted PHP reference identity. Fixed object/resource/stream,
high-precision, Native/typed-object, Box, and `std`-container locals remain
non-referenceable because those types already carry identity/handle semantics.
Typed properties and PHP array elements continue to use Zend references and
their normal type-source behavior.

TypePHP is always strict. Project sources no longer need
`declare(strict_types=1)`; the directive remains accepted as a redundant PHP
compatibility declaration, while `strict_types=0` is rejected.

### Breaking: compile-time API namespace cleanup

TypePHP compile-time APIs now occupy only two global class symbols:

- `Type::*` describes types used by extension-method metadata. It does not
  execute conversions or other built-in operations.
- `std::*` contains TypePHP built-in compile-time functions.

As with PHP class and method names, the `std` / `Type` class names and `std`
method names are case-insensitive. `Type::Int` and the other `Type` members are
class constants, so their constant names remain case-sensitive under PHP rules.

The former global compile-time functions have changed as follows:

| Before 0.8 | Since 0.8 | Notes |
| --- | --- | --- |
| `any($value)` | `std::any($value)` | Erases the static type to `mixed/any`. |
| `refval($target)` | `std::ref($target)` | Explicit reference wrapper for call arguments. |
| `expected($condition)` | `std::expected($condition)` | Emits the `EXPECTED(...)` branch hint. |
| `unexpected($condition)` | `std::unexpected($condition)` | Emits the `UNEXPECTED(...)` branch hint. |
| `objval($value, Foo::class)` | `std::object($value, Foo::class)` | Restores concrete object type information; the equivalent keyword method remains available as `$value->toObject(Foo::class)`. |
| `std::ordered_map($keyType, $valueType)` | `std::orderedMap($keyType, $valueType)` | Uses the standard camelCase spelling for a multi-word method name. |

No compatibility functions are installed in the global namespace. Applications
may define and call their own `any()`, `refval()`, `expected()`, `unexpected()`,
and `objval()` functions without being intercepted by the compiler.

`std::ref()` retains the previous reference-wrapper restrictions: its target
must be a variable, array element, or object property, and it is only valid as a
call argument wrapper. `toRef()` remains the equivalent keyword method.

All projects using the old spellings must update their source and rebuild.

### Compatibility policy before 1.0

TypePHP is still pre-1.0 software. Public compiler APIs, TypePHP-specific source
syntax, generated-code interfaces, configuration, and packaging may change
between minor releases. Breaking changes will be documented here, but users
should review the change log and run their full test suite before upgrading.

---

## 0.10.0（中文）

### 关键词方法可由 class 自行实现（类型契约固定）

从 0.10.0 起调整了方法优先级：由 TypePHP 编译的 class、trait、interface 现在可以声明 `toInt()`、`toFloat()`、
`toString()`、`toBool()`、`toArray()`。此前关键词方法完全内置：`toInt`/`toFloat`/
`toString`/`toBool` 的同名方法会被静默忽略，只有 `toArray` 会被校验。

类型契约不可更改，因为类型系统依赖它（例如 `toArray()` 一定是 `php::Array`）。
声明必须是 `public`、非 static、无参数，且返回类型与关键词完全一致，不可为
nullable、不可按引用返回，否则编译报错（现在这五个名称对 interface 和 Native
class 也同样校验，且不区分大小写）。当接收者的静态类声明了此类方法时，调用按普通
方法处理，优先于内置转换。`toString()` 的顺序为 `toString()`、`__toString()`、
默认转换。

对 `mixed`/`any`/`object` 接收者，`toInt`/`toFloat`/`toString`/`toBool` 在运行时检查（phpx 新增 `typephp_keyword_to_*`）：仅当对象的类声明了同名方法才调用并校验签名；其他值（含 `null`）仍直接走 Zend 转换。`php::toInt()` 及 `(int)$obj` 等强制转换不变。

`php::toArray()` 与其共用同一段签名检查。`toStream`、`toBigInt`、`toBigFloat`、`toDecimal`、`toObject`、`toStdList`、`toStdDict` 现在不允许普通 class 声明（编译报错；Native class 的显式转换方法不受影响）；运行时加载的类若声明了这些名称，动态路径会静默忽略。

扩展方法（`MethodsFor`）按接收者的静态类绑定。若已编译的子类声明了同名真实方法，仍调用扩展方法（与之前一致），但编译器现在会给出警告，避免误解。运行时才加载的子类不会被检测。

对象扩展方法调用现在会在运行时检查接收者（`$this` 与 `new` 除外）：接收者为 null 时抛出 PHP 的 `Call to a member function x() on null` Error，而不是把 null 传给扩展方法。

PHP 函数可能返回 `false` 的字符串/流/数组方法（`base64Decode`、`mbDetectEncoding`、`mbConvertEncoding`、`jsonEncode`，以及流的 `write/read/stat/tell/getChar/getLine/getContents/copy/getSocketName/recvFrom/sendTo/getRecord`）现在抛出 `TypeError`，不再静默转换 `false`（phpx 新增 `php::toExactString/Int/Array()`）。 `STREAM::enableCrypto()` 的返回类型改为 `var`（`true`、`false` 或 `0`），不再误报为 `int`。

`int`/`float` 的 `add/sub/mul/div/mod()`、`max()`、`min()`、`abs()` 以及 `float` 的 `pow()` 现为原生实现：结果类型与接收者一致（PHP 函数可能返回另一种数值类型），参数必须是同类型（`float` 也接受 `int`）；`int` 的 `abs(PHP_INT_MIN)` 与 C++ 一样回绕。`var` 参数在运行时检查（phpx 新增 `php::toExactInt/Float()`），类型不符抛出 `TypeError`，不做转换；字符串在编译期报错。`jsonDecodeToObject()` 在解码结果不是对象时抛出 `TypeError`（phpx 新增 `php::toExactObject()`）。

`toAny`、`toRef`、`instanceOf` 仍为保留名。已用不同签名声明这五个可自定义名称的代码，需改为符合关键词契约或重命名。

---

## 0.8.0（中文）

### 破坏性变更：默认使用原生标量存储

`use native_types` 已移除。推断出的 `int`、`float`、`bool` 局部变量现在默认分别
使用 `php::Int`、`php::Float`、`php::Bool`。这些变量的存储类型一旦确定便不会因为
后续操作需要 PHP 动态语义而被编译器自动提升为 `php::Var`。

只保留两个显式出口：

- `use varint_types` 是文件级模式，使推断出的整数使用 `php::Var`，保留 PHP 的
  整数溢出转浮点、整数除法产生非整数结果等 Zend 算术语义；它不会装箱 `float`
  或 `bool`。
- `std::any($value)` 只擦除该表达式的静态类型。以它初始化的变量使用 `php::Var`，
  可参与引用或其他动态值操作。

例如 `$i = 100` 现在固定为整数局部变量。由于 PHP 的 foreach key 类型为
`int|string`，之后复用 `$i` 作为 key 会在编译期报错；确需复用时，应写成
`$i = std::any(100)` 或在文件中声明 `use varint_types`。升级项目必须删除
`use native_types`，并且只为真正依赖 Zend 整数扩展语义的文件添加新兼容模式。

固定 `int`、`float`、`bool`、`string`、`array` 局部变量现在使用强类型原生引用。
稳定的局部别名，以及静态可解析 TypePHP 调用上的精确引用参数，会直接生成 C++ `T&`，
不装箱、不创建 Zend reference。绑定必须位于函数顶层、只发生一次且不得逃逸；重新绑定、
`unset`、引用捕获/返回，或把引用存入 PHP 槽位都会在编译期拒绝。

Native Class 中固定类型为 `int`、`float`、`bool`、`string`、`array` 的属性，现在也可
直接传给静态可解析调用中类型完全匹配的引用参数。编译器将其生成为仅在本次调用期间
有效的 C++ `T&`，同时精确保活 Native 接收对象；这并不会为字段开放通用 PHP 引用，
`=&`、`std::ref()`、动态调用及其他可能逃逸的引用形式仍被禁止。显式声明为 `any` 的
属性继续使用动态 Zend reference 模型。

动态调用与 Closure 继续使用既有 Zend reference 路径，并要求显式使用 `std::ref()` /
`toRef()`。调用级 bridge 在返回时检查类型并拒绝临时引用逃逸；需要完整 PHP 引用身份时
应使用 `std::any()`。固定 object/resource/stream、高精度值、Native/typed object、Box
和 `std` 容器仍然禁止取引用，因为这些类型本身已有 identity/handle 语义。Typed
Property 与 PHP 数组元素继续使用 Zend reference 及其 type source 约束。

TypePHP 始终使用严格类型，项目源码不再需要 `declare(strict_types=1)`。该声明仍作为
冗余的 PHP 兼容语法被接受，而 `strict_types=0` 会被拒绝。

### 破坏性变更：整理编译期 API 命名空间

TypePHP 编译期 API 现在只占用两个全局类符号：

- `Type::*` 仅描述扩展方法元数据等场景使用的类型，不执行类型转换或其他内置操作。
- `std::*` 承载 TypePHP 内置编译期函数。

遵循 PHP 的类名与方法名规则，`std` / `Type` 类名以及 `std` 方法名均不区分
大小写。`Type::Int` 等成员属于类常量，因此其常量名仍按 PHP 规则区分大小写。

原全局编译期函数迁移如下：

| 0.8 之前 | 0.8 起 | 说明 |
| --- | --- | --- |
| `any($value)` | `std::any($value)` | 将静态类型降级为 `mixed/any`。 |
| `refval($target)` | `std::ref($target)` | 调用参数的显式引用包装器。 |
| `expected($condition)` | `std::expected($condition)` | 生成 `EXPECTED(...)` 分支提示。 |
| `unexpected($condition)` | `std::unexpected($condition)` | 生成 `UNEXPECTED(...)` 分支提示。 |
| `objval($value, Foo::class)` | `std::object($value, Foo::class)` | 恢复具体对象类型；仍可使用等价关键词方法 `$value->toObject(Foo::class)`。 |
| `std::ordered_map($keyType, $valueType)` | `std::orderedMap($keyType, $valueType)` | 多单词方法统一使用 camelCase 命名。 |

TypePHP 不在全局命名空间安装兼容函数。应用可以自行定义并正常调用
`any()`、`refval()`、`expected()`、`unexpected()` 和 `objval()`，编译器不会拦截。

`std::ref()` 延续原引用包装限制：目标必须是变量、数组元素或对象属性，且只能作为
调用参数包装器使用。`toRef()` 仍是等价的关键词方法。

使用旧写法的项目必须修改源码并重新编译。

### 1.0 之前的兼容性策略

TypePHP 目前仍处于 1.0 之前。公开编译器 API、TypePHP 专有源码接口、生成代码接口、
配置和打包方式都可能在次版本中发生变化。破坏性变更会记录在本文件中；升级前请阅读
变更记录，并运行项目的完整测试。
