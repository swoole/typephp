# C++ Native Class Fields Design

**Phase 1 is in progress.** TPC accepts `#[Native]` classes in `.stub.php` files. Section 7 lists the full acceptance criteria.

## 1. Goals and Phase 1 scope

A C++ Native Class stores third-party C++ values such as buffers, sockets, and smart pointers directly inside a Native Object. PHP calls typed methods and C++ manages the resources. Ordinary `#[Native]` classes retain their existing rules for fixed-width scalars, containers, construction, and cloning.

### 1.1 Method implementation and field storage

**The file suffix selects who implements the methods. Either `#[CxxExtends]` or `#[CxxType]` selects the C++ Native Class object model.** Classify each class independently, even within a single stub.

| Declaration | Fields and object model | Concrete method implementation | Files TPC generates for the class |
|---|---|---|---|
| `#[Native]` in a regular `.php` file | Ordinary Native Class | TPC compiles the PHP method bodies | Existing generation pipeline |
| `#[Native]` in `.stub.php` with neither `#[CxxExtends]` nor `#[CxxType]` | Ordinary Native Class | Developer supplies `.cpp` | **Only `.h`** |
| `#[Native]` in `.stub.php` with `#[CxxExtends]` or at least one `#[CxxType]` field | C++ Native Class with optional ordinary fields | Developer supplies `.cpp` or `.cc` | Dedicated `.h` and `.gc.cc` as described in Section 6 |

In `.stub.php`, either `#[CxxInclude]` or `#[CxxExtends]` on a class implies `#[Native]`. Explicit annotations remain valid. A class with only `#[CxxInclude]` follows ordinary Native Class rules. Regular `.php` files cannot use `#[CxxInclude]`, `#[CxxExtends]` or `#[CxxType]`.

### 1.2 Ordinary Native stub example

`counter.stub.php` uses neither `#[CxxExtends]` nor `#[CxxType]`. `NativeCounter` need not be `final`. PHP can read and write `$value` as an ordinary Native property.

```php
<?php
#[Native]
class NativeCounter
{
    public int $value = 0;

    public function add(int $delta): int {}
}
```

TPC emits only `php_nativecounter.h`, defining the class layout and declaring `add`. The developer supplies its sole definition in `counter.cpp`.

```cpp
#include <php_nativecounter.h>

php::Int php_nativecounter::add(php::Int delta) {
    value += delta;
    return value;
}
```

After `$counter = new NativeCounter(); $counter->add(3);`, PHP reads `3` from `$counter->value`. Ordinary Native Class rules apply to field defaults, visibility, inheritance, virtual dispatch, cloning, and GC. An empty stub body provides no evidence about side effects. Optimizations such as stack promotion still require proof of escape behavior or purity.

### 1.3 C++ Native Classes are implicitly final

Either C++ Native Class condition in Section 1.1 activates the following rules.

- A named `#[Native]` class in `.stub.php` may omit `final` or declare it explicitly. Set the effective `final` flag before checking PHP inheritance and always emit `final` on the C++ class definition.
- `#[CxxExtends]` permits public inheritance from one external C++ class. Reject PHP `extends`, `implements`, traits, `abstract`, `__clone()`, and `clone`. Reject PHP subclasses even when discovered before their parent.
- PHP cannot access `#[CxxType]` fields. Unmarked properties retain the usual Native Class typing, visibility, access, and GC rules.
- Each object is constructed once on the Native Heap. PHP assignment, argument passing, and insertion into supported typed containers copy only the object pointer. Objects cannot enter ZendVM dynamic calls, `var`, or a PHPX Box.

## 2. Combining a C++ base and opaque fields

[cpp-class.stub.php](../../examples/native/cpp-class.stub.php) declares the layout and method ABI. [my_header.h](../../examples/native/my_header.h) defines the example dependencies. PHP can access `$count` and `$label`. It cannot access `$myString` even though the field is `public`.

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

The compiler emits a dedicated `php_cppnativeclass.h` header. This excerpt omits GC declarations and per-field checks. Deleting the four special members prevents a copy or move from leaving `socket` bound to the original object's `buffer`.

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

[cpp-class.cc](../../examples/native/cpp-class.cc) defines the constructor and methods. It validates the capacity before converting it to `std::size_t`. Construct `my_lib::BufferBase` first, then initialize `buffer` using the protected `capacity()` method. Members initialize in declaration order, so `buffer` must precede `socket` and `sharedBuffer`. Destruction follows the reverse order.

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

## 3. Declarations and ABI

### 3.1 Stub methods

Both stub forms support `public static function limit(int $value): int {}`. For a Native class `Reader`, TPC declares `static php::Int limit(php::Int value);` in the generated class. Implement it in the source file without repeating `static`. A call to `Reader::limit(42)` uses the same C++ exception adapter as an instance call and constructs no `Reader`.

```cpp
// reader.cpp
#include <php_reader.h>

php::Int php_reader::limit(php::Int value) {
    return value < 0 ? 0 : value;
}
```

Declare concrete methods in both kinds of Native stub with empty bodies. TPC never generates implementations for those methods. Parameters and return values follow the existing explicit stub ABI types and signature rules for constructors and destructors. `#[CxxType]` cannot annotate parameters or return values. Method names and parameter declarations reuse the Native ABI name mapping and `getNativeMethodParameterDeclarations()`. External definitions must match the generated header.

**Ordinary Native stubs** retain ordinary construction and destruction. When a stub declares `__construct` or `__destruct`, the `.cpp` file defines the corresponding Native member method. TPC places field initialization and the internal helpers that invoke those methods in the header. Developers need not reimplement ordinary C++ construction or destruction.

**C++ Native Classes** map `__construct` to the C++ constructor `T(args...)`. There is no second callable `__construct` member. PHP cannot explicitly call the constructor again. If the stub omits `__construct`, the header declares `T()` and the developer defines it in `.cc`, optionally as `T::T() = default` outside the class. If the stub declares `__destruct()`, the developer separately implements `void T::__destruct()` as described in Section 4. Library mode retains the `#[NoExport]` constraint. Phase 1 does not publish an external class ABI.

Local stub functions, instance methods and static methods can take and return concrete Native Objects as typed C++ pointers. A container parameter such as `std::map<string, Reader> $items` maps to `php::StdMap<php::Str, php_reader *> &items`. The reference is valid only during the call. A stub can return an element or the entire container. See the [verification results and compiler diagnostics](NATIVE_CLASS_OBJECT.md#91-native-call-verification).

When returning a container of Native Objects, the generated C++ function returns `void` and takes the caller’s rooted output container by reference as its first argument. Fill it during the call and do not retain the reference.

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

### 3.2 `#[CxxInclude]` and headers

The class attribute accepts a list of header names. `"<map>"` uses the system or configured include paths. Resolve `"my_header.h"` relative to the **stub directory** and ensure the generated header finds that same file from the build directory. Diagnose missing local files, empty paths, newlines, and invalid quotes at the attribute. Deduplicate entries in first-seen order to preserve dependencies.

Each target emits `<cpp_class_name>.h` in its own generated directory. The filename contains neither a target name nor a source path hash. Reject collisions within a target. Include `<phpx.h>` and required standard headers first, then the declared dependencies. Both the generated per-source declaration header and the external `.cc` include this dedicated header. `php_<target>_runtime_decl.h` retains forward declarations and other runtime declarations only.

### 3.3 `#[CxxExtends]` and single C++ inheritance

This non-repeatable class attribute takes one positional argument. Both `::class` and string forms follow Section 3.4. `#[CxxExtends("my_lib::Reader<int, 4>")]` names a single template base. Commas inside template arguments do not separate bases. Reject empty types, arrays, repeated attributes, multiple arguments, `"A, B"`, access specifiers, and `virtual`.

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

Even without opaque fields, this declaration produces `class php_nativereader final : public my_lib::BufferBase`. The external `.cpp` constructor invokes the base constructor in its initializer list. Omitting the base initializer requires an accessible default constructor.

- PHP knows only `NativeReader`. Store the C++ base name separately from PHP `ClassDef::extends`. Never register a PHP parent, inherited members, or an `instanceof` relationship. PHP can call only methods declared in the stub. C++ implementations can access base methods subject to C++ visibility.
- The dedicated header must see a complete base class that permits derivation and safe destruction. Abstract bases are allowed if the derived class implements every pure virtual method with a matching C++ ABI signature. If the stub ABI cannot express an override, supply an external adapter base. After the class definition, emit `static_assert(!std::is_abstract_v<php_nativereader>)` and `static_assert(std::is_nothrow_destructible_v<php_nativereader>)`.
- Native GC owns the complete object. The base and its subobjects follow the same restrictions on GC references as opaque fields. A temporary base pointer is a borrow valid only during the object's lifetime. Never store it as a GC root, convert it into a PHP object, or use it for `delete`. Allocation, marking, identity comparisons, and destruction use the complete derived object's address and descriptor. Never assume the base subobject has offset zero.

### 3.4 `#[CxxType]` and access checks

| Form | Resolution |
|---|---|
| `my_lib\Buffer::class` | Apply PHP namespace and `use` rules, preserve case, and replace `\` with `::`. No matching PHP class is required. |
| `\std\string::class` | Global `std::string`. Under `namespace Demo`, an unimported `std\string::class` resolves to `Demo::std::string`. |
| `"std::vector<std::string>"` | PHP name resolution does not apply to a C++ type string. Use strings for templates. The C++ compiler validates the resulting type. |

Fields must be non-static instance properties without a PHP type. Reject PHP reads, writes, compound assignments, references, `isset`, `unset`, subscripts, `foreach`, and passing the field through a container. Every path reports `opaque C++ field cannot be accessed from PHP` at AOT time. Dynamic fallback is forbidden.

C++ fields use the original PHP property names. Reject invalid C++ identifiers, keywords, reserved names, and collisions with generated members or methods. Ordinary private fields retain the `__private_<class>__` prefix.

### 3.5 Field type checks

Allowed types include C++ scalars, value types, containers, and `std::unique_ptr`, `std::shared_ptr`, or `std::weak_ptr` referring to pure C++ objects. For both attribute forms, check the resolved type of every field in the generated header, including aliases. The following example checks `buffer`. Emit each check in its own scope.

```cpp
using Field = decltype(php_cppnativeclass::buffer);
static_assert(!std::is_pointer_v<Field> && !std::is_member_pointer_v<Field>);
static_assert(!std::is_reference_v<Field> && !std::is_const_v<Field>);
static_assert(!std::is_base_of_v<php::Variant, Field>);
static_assert(!std::is_same_v<std::remove_cv_t<Field>, zval>);
static_assert(std::is_object_v<Field> && std::is_nothrow_destructible_v<Field>);
```

These checks cover the top-level type only. The C++ types in `.stub.php` and the external `.cc` are trusted C++ code. Developers must keep PHP values, `zval *`, `php::Var`, Native pointers, and callbacks capturing them out of opaque fields, including nested containers and smart pointers. GC never scans these fields. Internally, `TcpSocket` may borrow the pure C++ `Buffer` in the same object because it is constructed earlier and destroyed later. The borrow must stay within that lifetime.

## 4. Lifetime and exception boundaries

For calls from TypePHP into C++, `tpc` checks object arguments it cannot prove non-null before entering the external implementation, including constructor arguments. If a function or method declared to return `Item` returns `nullptr`, the caller immediately throws `Error`. Declare `?Item` in the stub if a null result is valid. These checks preserve the native pointer type. Direct calls between C++ implementations remain the provider’s responsibility.

Sections 4.1 and 4.2 describe the lifetime of C++ Native Classes. The external call exception rules in Section 4.3 apply to both kinds of Native stub.

### 4.1 Construction and publication

Constructors generated by `NativeClassSupportTrait::genNativeObjectRuntimeDefinition()` catch exceptions from PHP constructor bodies and call `php::nativeConstructorFailed()`. When an external C++ constructor throws directly, `php::nativeConstructObject<T>()` abandons the unfinished object's storage. Phase 1 therefore requires the following sequence.

1. **Before allocation**, the caller roots all live Native arguments. Allocation may trigger GC. Allocate storage using the descriptor's `sizeof(T)` and `alignof(T)`, temporarily root it, then invoke placement new.
2. **During construction**, including base construction, member initializers and the constructor body, do not publish `this`, call back into PHP, trigger Native GC, or suspend execution. `__gc_trace` cannot safely visit unconstructed fields. Move callbacks and publication into a second method such as `start()`, explicitly called after construction succeeds.
3. **On success**, store the result in a traced root or field before the next operation that can trigger GC. PHP aliases can now access the same instance. External methods must also protect live Native temporaries across calls that may trigger GC.
4. **On failure**, C++ destroys fully constructed members and base subobjects in reverse order. The allocation helper abandons the storage before the call boundary handles the exception. Never run `~T()` or `__destruct()` on an incomplete object or release its storage twice. If the second method fails, construction has already completed and ordinary GC rules apply.

### 4.2 Reachability and destruction

- `__gc_trace` follows ordinary Native pointer properties and Native entries in ordinary typed container fields only. A PHP-side `std::vector<CppNativeClass>` stores `php_cppnativeclass *`. A `php::NativeContainerRootFrame` protects local containers. Container fields are traced through their owner. Existing `TP-005` container restrictions remain in force.
- Disable `NativeScalarObject<T>` specialization, stack promotion, `NativeStackSlot`, `copyObject`, `nativeClone<T>()`, and virtual clone. A factory that copies application data must allocate a fresh instance through Native GC. External code must never manually `delete`, move, or destroy managed instances.
- When the stub declares `__destruct()`, retain `__typephp_destructor_state`, `__typephp_finalize_destructor()`, `__typephp_suppress_destructor()`, and the descriptor's `_finalize` and `_suppress_finalize` hooks. Invoke the method automatically at most once through `NativeFinalizerChain`, then rescan roots. Keep resurrected objects alive without repeating the finalizer at eventual collection.
- For a fully constructed object confirmed unreachable, the descriptor's `_destroy` calls `~T() = default` once. C++ deduces the exception specification from members and the base. The header checks `std::is_nothrow_destructible_v<T>`. Explicit `noexcept` could mask a potentially throwing base destructor. C++ destroys members in reverse order, then the base. GC releases storage last. Destructors must never call PHP methods.

### 4.3 Exception translation

The compiler generates exception adapters for calls from TypePHP into external constructors, methods, and `__destruct()`. For ordinary Native stubs, translate exceptions from external methods before entering existing PHP constructor failure handling or the finalizer chain. For C++ Native Classes, the constructor adapter surrounds the entire `nativeConstructObject<T>()` call so member initialization failures complete cleanup first. Generated PHP `catch` blocks match `zend_object *`. Allowing a C++ exception to cross them directly would bypass PHP exception handling.

| Exception in matching order | Action |
|---|---|
| PHPX / Zend exception | Preserve the original exception object and rethrow it. |
| `std::bad_alloc` | Use the runtime's out-of-memory path. Avoid allocating during translation. |
| Other `std::exception` | Copy the `what()` message into a PHP `RuntimeException` and throw it through PHPX. |
| Unknown C++ exception | Report the class, method, and call site and terminate the current execution. Never fabricate a successful result. |

Propagated PHP exceptions follow existing `catch`, `finally`, and finalizer chaining rules. Fatal paths do not guarantee PHP cleanup. Targets using `PHPX_NO_EXCEPTION` cannot rely on C++ catch handlers. If a backend cannot satisfy this contract, diagnose the unsupported configuration at compile time.

## 5. Constant defaults

This section specifies default generation for C++ Native Classes. Ordinary Native stubs retain existing Native property initialization semantics.

### 5.1 Preserve array syntax

Validate constant expressions with `ConstantExpressionValidator`. Walk `Expr\Array_` directly, recording each item's explicit key, key type, order, and source location. Then apply the constant evaluation rules from `NativeGlobalTypeResolver` to keys and scalar leaves. Evaluating a PHP array first would convert numeric string keys to integers and overwrite duplicate keys. Reject variables, calls, references, and unpacking.

- Sequences and constructor arguments accept either an unkeyed list or consecutive explicit integer keys starting at 0. Do not mix forms. Both `[10, 20]` and `[0 => 10, 1 => 20]` are valid sequences.
- Maps require explicit keys of one type, either `int` or `string`, matching the target key type. Preserve the string key in `["0" => 10]`. Reject duplicate keys, mixed key types, and `[1, "a" => 2]`. Point diagnostics to the conflicting item.
- Use the target type to distinguish sequences from maps before checking nested elements recursively. Preserve the key in `[0 => 10]` for an integer-keyed map. Reject keyed arrays on custom types that cannot be identified as maps. Do not guess C++ constructor overloads.

### 5.2 Emit initializers

| Target | Stub default | Emission rule |
|---|---|---|
| Scalar or string | `100`, `"hello"` | `T field = literal;`. Check the range of known numeric types at compile time. |
| `std::vector`, `std::list`, `std::deque`, `std::set` | `[1, 2]` | `T field{1, 2};` |
| `std::array<T, N>` | `[1, 3, 5]` | The list must contain exactly N elements. Emit `{{1, 3, 5}}` to initialize the underlying array explicitly, including nested arrays. |
| `std::map`, `std::unordered_map` | `["a" => [1, 2]]` | `T field{{"a", {1, 2}}};` |
| Ordinary C++ class or aggregate | `[0, "", 0.0]` | `T field{0, "", 0.0};` |
| Variable-size container or ordinary class | `[]` | `T field{};` for value initialization. |
| Smart pointer | Omitted | Default to an empty pointer. Supply nonempty values in the external constructor. |

Emit `T field{};` for known scalars without defaults. Declare other fields without defaults as `T field;`. Developers must explicitly initialize members without default constructors and aliases hiding scalar types. Escape quotes, backslashes, control characters, and non-ASCII bytes without ambiguous adjacent escapes. For embedded NUL bytes use explicit lengths with `std::string` and `php::Str`, for example `std::string("a\000b", 3)`. Reject targets that cannot preserve the length.

Use braces for all arrays. C++ handles `std::initializer_list` precedence, overload resolution, and narrowing diagnostics. To request parentheses, omit the stub default and specify the initializer in the `.cc` constructor. Member initializers override in-class defaults. Emit ordinary PHP property constants in the header as well, without relying on source-local literal tables. Never generate or call `typephp_native_initialize_fields__()` for these classes. A second assignment could target a non-assignable member.

## 6. Code generation and builds

### 6.1 Header-only generation for ordinary Native stubs

Emit only `<cpp_class_name>.h` for each class. The header contains the complete class definition, property layout, and method declarations. TPC emits no `.cpp`, `.cc`, or `.gc.cc` for that class and supplies no placeholder definitions for empty stub methods. The developer adds the implementation file to the build. The linker diagnoses missing or duplicate definitions.

To preserve ordinary Native semantics, define compiler-owned initialization, tracing, destruction, and virtual dispatch helpers as `inline` functions in the header. Use a C++17 `inline` variable with external linkage for the descriptor. Translation units including the header must share the same descriptor address. Per-file `static` copies would break that identity.

### 6.2 C++ Native Classes

| File | Owner | Responsibilities |
|---|---|---|
| `php_cppnativeclass.h` | Compiler | Complete layout, method declarations, in-class defaults, deleted copy and move operations, defaulted destructor, type checks, and GC symbol declarations. |
| `php_cppnativeclass.gc.cc` | Compiler | Include the dedicated header and provide the sole definitions of the descriptor, `__gc_trace`, `_destroy`, and optional finalizer helpers. |
| `cpp-class.cc` | Developer | Include the dedicated header and define the constructor, business methods, and optional `__destruct()`. |

`Preprocessor` currently excludes stubs from `$sortedFiles` and `Translator::genStubWrappers()` skips Native Classes. Keep both rules. After preprocessing, collect both kinds of Native stub from the symbol table, deduplicate by fully qualified class name, and emit headers before compiling any dependent sources. Emit an extra GC translation unit only for C++ Native Classes. Add each `.gc.cc` to the target's compile and link inputs exactly once. Callers of these classes reference only the descriptor declaration. Neither kind of stub emits Zend wrappers.

### 6.3 Compiler changes

- Register the attributes in `CompileTimeAttributeRegistry` and `src/polyfills.php` and update the registry tests. `Preprocessor` must classify classes consistently during discovery and preprocessing, recording external method implementation, the resolved C++ base, and the presence of opaque fields independently, together with each `PropertyDef`'s `cxxType` and default AST. Relax the PHP type requirement only for valid opaque fields. Keep the ordinary fixed-width rules in `NativePropertyTypeLowering`.
- Separate layout, method declarations, and GC definitions in `NativeClassSupportTrait`. `Translator` adds the dedicated files to the build graph and emits exception adapters at call sites. `PropertyAccessTrait`, `AssignOpTrait`, and `CompilerBase` share the same opaque access check.
- Incremental builds track the stub, C++ base and its headers, field order and types, constant defaults, method ABI, generator version, compiler flags, and direct and transitive headers. Layout or ABI changes rebuild all affected translation units, including external `.cpp` and `.cc` files and any applicable `.gc.cc` files. Changing only a method implementation permits reuse of unchanged callers. A stable filename alone cannot establish cache validity.

### 6.4 Integration order and current status

1. [NativeStubDeclaration](../../src/NativeClass/NativeStubDeclaration.php) reads `#[CxxInclude]`, `#[CxxExtends]` and `#[CxxType]` after PHP name resolution. The preprocessor stores field and base metadata and sets the implicit `final` flag before inheritance checks. [Declaration tests](../../phpunit/src/NativeClass/NativeStubDeclarationTest.php) cover classification and invalid declarations.
2. The generator emits dedicated headers for both kinds of stub and an additional `.gc.cc` for each C++ Native Class. [Compilation tests](../../phpunit/src/NativeClass/NativeStubCompilationTest.php) check defaults, direct calls and invalid access. The [mixed project](../../phpunit/code/incremental-declarations/cxx-native) exercises a template base, containers, cloning and exceptions.
3. Windows checks cover linking, exception translation, constructor failure, object resurrection, resource release order and rebuilding after a transitive header changes. The mixed project checks the cleanup sequence at runtime. Cross-platform verification is still pending. Native enum rules remain unchanged.

## 7. Acceptance criteria and future work

Phase 1 requires generated-code checks, negative compilation tests, and runtime tests.

| Scenario | Expected result |
|---|---|
| Ordinary Native stub | `NativeCounter` generates only `php_nativecounter.h`. Link it with `counter.cpp` and verify the initial value and `add(3)`. Two callers see the same descriptor address. Ordinary clone behavior is preserved. |
| Mixed stub | Declare both kinds of Native Class in one file. Only the C++ Native Class produces a `.gc.cc` file. Neither class gets empty method definitions. |
| Opaque field example and cross-file calls | Two PHP sources share one stub and link one descriptor. `run(42)` returns `"42"`. An update to `$count` through an alias is visible on the original object. |
| Implicit final | Test `#[CxxExtends]` alone, `#[CxxType]` alone, and both together. Explicit and omitted `final` produce identical C++ class declarations. Reject PHP subclasses in both file orders. |
| C++ base | Verify template bases, protected methods, pure virtual overrides, failed base construction, and destruction order. Reject PHP inheritance, multiple bases, direct access to undeclared base members, and missing pure virtual overrides. |
| Opaque field access and types | Reject static opaque fields, name collisions, and PHP access. C++ compilation rejects pointer aliases, references, throwing destructors, copies, and moves. |
| Construction failure | PHP catches negative capacity and a throwing member constructor. `finally` runs once. Completed members unwind in reverse order and `__destruct()` does not run. |
| Methods and collection | Verify exception translation, container roots, survival across GC, at-most-once finalization after resurrection, and exactly one release of each RAII resource. |
| Defaults and incremental builds | Check string keys, duplicate keys, nested arrays, embedded NULs, and narrowing errors. Changes to dependency headers or field layout must never link stale objects. |

Phase 2 can explore PHP-side Native inheritance, interfaces, traits, explicit constructor expressions, and library ABI publication. Multiple and virtual C++ inheritance are outside Phase 1.

## 8. Related documents

- [Native Class Object design](NATIVE_CLASS_OBJECT.md)
- [Mixed C++/PHP](MIXED_CPP_PHP.md)
- [AOT and PHP incompatibilities](INCOMPATIBLE_PHP_FEATURES.md)
