# C++ Native Class Fields Design

> Status: design draft (not implemented yet). Reference example: `examples/native/cpp-class.stub.php`, `examples/native/my_header.h`, `examples/native/cpp-class.cc`.

## 1. Goal and Scope

TypePHP `#[Native]` classes already support fixed-width scalar fields (`int8` … `uint64`, `float32`) and `std::` containers, but PHP expressions still use PHP scalar types (`int`, `float`). There is no way to embed an arbitrary third-party C++ value type (such as `my_lib::Buffer`, `std::map<std::string, std::string>`, or `std::shared_ptr<T>`) directly as a Native Class field.

This design extends `#[Native]` classes with direct C++ field storage:

1. Relax the `#[Native]` restriction in `.stub.php` so a C++ Native Class layout and method ABI can be declared there. Method bodies are empty; implementation lives in external C++, matching the semantics of PHP extension stubs. **Ordinary `#[Native]` classes still get compiler-generated constructors; C++ Native Classes emit C++ declarations only, with no generated constructor or method implementation** (compiler-owned GC metadata, `__gc_trace`, and the defaulted destructor are still emitted).
2. Fields marked with `#[CxxType]` are **opaque**: the C++ side owns a by-value C++ object, and the AOT compiler forbids PHP code from reading or writing those fields.
3. The same `#[Native]` class may also declare ordinary PHP-typed properties, which retain normal Native Class field semantics and remain readable/writable from PHP.
4. Raw pointers and references are not supported; indirect C++ ownership must use smart pointers.

## 2. Complete Example

`examples/native/cpp-class.stub.php`:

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

    // Properties without #[CxxType] keep ordinary Native field semantics and stay PHP-accessible
    public int $count = 0;
    public string $label = "ready";

    public function __construct(int $a, float $b, string $c) {}
    public function run(int $x): string { }
}
```

The compiler emits a **dedicated header** `<C++ class name>.h` for each C++ Native Class containing `#[CxxType]` (here `php_cppnativeclass.h`, a stable name with no target name or source-file path hash) for external `.cc` files to include. Generated content (conceptual form, driven by `#[CxxInclude]` and constant defaults):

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

- The parameterized constructor and methods are **declarations only, with no compiler-generated definitions**; `cpp-class.cc` provides them. `~php_cppnativeclass() noexcept = default;` is emitted in the dedicated header so external `.cc` need not define a destructor.
- The compiler-generated per-source declaration header includes this dedicated header so other generated translation units see the full field layout; `php_<target>_runtime_decl.h` continues to hold only forward declarations and other runtime declarations.
- All constant defaults (including ordinary PHP-typed properties) are emitted as in-class default member initializers in the dedicated header. C++ Native Classes **do not generate** a `typephp_native_initialize_fields__()` implementation.

`examples/native/cpp-class.cc` includes only that dedicated header and defines the constructor and methods; its member initializer list initializes fields that depend on constructor arguments or C++ runtime construction:

```cpp
// Generated from cpp-class.stub.php; #[CxxInclude] headers are included by this dedicated header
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

- C++ initializes members in **declaration order**, not initializer-list order. The developer is responsible for list ordering and dependencies (e.g. `socket(buffer)` requires `buffer` to be declared first); a wrong order may cause warnings or undefined behavior.
- `<phpx.h>`, the `#[CxxInclude]` headers, and the class definition are already provided by the dedicated header; `.cc` must not include them again.

## 3. Syntax Specification

### 3.1 `#[Native]` in `.stub.php`

Current rules forbid `#[Native]` in `.stub.php` (`compiler/src/Preprocessor.php:2016`), exclude stub files from `$sortedFiles` (`Preprocessor.php:310`), and skip `nativeObject` in `genStubWrappers()` (`compiler/src/Translator.php:10069`). This design relaxes those restrictions:

- `discoverNativeClassDeclarations()` and preprocessing accept `#[Native]` classes in `.stub.php` (`isPhpFileForNativeDiscovery()` already matches the `.php` suffix, covering `.stub.php`, `Preprocessor.php:181-184`).
- Methods declared in a stub may have empty bodies and **need not** be marked `abstract`, matching PHP extension stubs; the compiler emits external C++ ABI declarations implemented by `.cpp`. **Ordinary `#[Native]` classes still get compiler-generated constructors and field initialization; C++ Native Classes emit no constructor or method bodies.**
- Existing requirements for explicit ABI types on stub functions/methods and parameters remain (`Preprocessor.php:1476`, `1683`).
- Exported C++ Native Classes in library mode still follow the `#[NoExport]` rule (`Preprocessor.php:2023`).

### 3.2 `#[CxxInclude]` and the Dedicated Header

Class-level compile-time attribute taking a list of header name strings:

- `"<...>"` → `#include <...>` (system header or header on the include path)
- `"..."` → `#include "..."` (project-local header)

Each C++ Native Class containing `#[CxxType]` gets a dedicated generated header `<C++ class name>.h` (e.g. `php_cppnativeclass.h`, stable name with no target name or source-file hash). `#[CxxInclude]` headers are written into that dedicated header, after `<phpx.h>` and before field declarations; the compiler-generated per-source declaration header includes it. `.cpp` includes only the dedicated header and must not repeat them.

> TBD: deduplication and generated-header caching when multiple C++ Native Classes share dependencies (left open for now).

### 3.3 `#[CxxType]`

Property-level compile-time attribute selecting C++ field storage. The field itself declares **no PHP type**:

| Form | Applies to | Mapping example |
|---|---|---|
| `Foo\Bar::class` | ordinary C++ types (global or namespaced) | `std\string::class` → `std::string`; `my_lib\Buffer::class` → `my_lib::Buffer`; `uint8_t::class` → `uint8_t` |
| `"..."` | C++ types with template arguments | `"std::vector<std::string>"`, `"std::map<std::string, std::string>"`, `"std::shared_ptr<my_lib::Buffer>"` |

Rules:

- `::class` is a PHP compile-time string constant; it does not require a real PHP class with that name. The compiler replaces `\` with `::`, preserving original case (`std\string::class` → `std::string`, `my_lib\Buffer::class` → `my_lib::Buffer`, `uint8_t::class` → `uint8_t`).
- `::class` follows standard PHP name resolution unchanged: the compiler takes the resolved class-name string from PHP and replaces `\` with `::`. Under `namespace Demo;`, `std\string::class` is `Demo\std\string` by PHP syntax (mapped to `Demo::std::string`); to refer to the C++ global `std::string`, use normal PHP syntax `\std\string::class` or `use std;` followed by `std\string::class`. The example stub is in the global namespace, so `std\string::class` resolves to `std\string`.
- The string form (e.g. `"std::vector<std::string>"`) is a verbatim C++ type string: the compiler uses it as-is, with no `\` → `::` replacement and no influence from PHP namespaces or `use` declarations. Types with template arguments must be written as strings because PHP type syntax does not accept `<...>`.
- `#[CxxType]` fields are opaque: the AOT compiler rejects PHP reads, writes, references, `unset`, use as `std::` container elements, and `foreach` access.
- Generated C++ field names are the raw PHP property names, **without** an `__private_<class>__` prefix. Access protection is enforced by AOT diagnostics rather than name mangling.
- Properties without `#[CxxType]` continue through the existing Native field path (`NativeClassSupportTrait::getNativeObjectPropertyType()` / `promoteNativeObjectPropertyValue()`) and remain readable/writable from PHP.
- **`#[CxxType]` applies only to properties**: stub method parameters and return types never contain C++ types and continue to use the existing explicit ABI types (`Preprocessor.php:1476,1683`). C++ types appear only in fields and inside `.cc` implementations.

## 4. Types, Pointers, and the Safety Boundary

**Top-level principle: the PHP side is Safe (GC-managed, reference-safe, type-checked), while the C++ side is Unsafe (manual/RAII lifetime, no GC tracing). The boundary is one-way: `#[CxxType]` fields may contain only pure C++ types and must never bridge PHP or Native objects.**

- By convention, allowed: C++ scalars, value-semantic classes, `std::` containers/strings, and smart pointers (`std::unique_ptr<T>`, `std::shared_ptr<T>`, `std::weak_ptr<T>`), where smart pointers refer only to C++ objects.
- By convention, forbidden: raw pointers (`T*`), references (`T&`), and `const` members that break default construction or assignment.
- **The compiler performs no static safety check on the string form `#[CxxType("...")]`.** The C++ side is inherently Unsafe, and `.stub.php` is treated as part of C++ code rather than PHP code. Opaque fields must not bridge PHP/Native objects (such as `std::vector<php_cppnativeclass *>`, `zval*`, or `php::Var*`), because they bypass PHP GC tracing and cause undefined behavior; this is the developer's responsibility.
- PHP-side `std::vector<CppNativeClass>` remains a Safe container: elements are `php_cppnativeclass *` traced by `php::NativeContainerRootFrame`, independent of C++ opaque fields and subject to existing container rules such as `TP-005`.
- Smart pointers manage C++ heap objects, not PHP/Native GC roots; `__gc_trace` still marks only Native pointer fields (`NativeClassSupportTrait.php:2586-2592`) and requires no change.
- **Destruction**: C++ destructors of opaque fields must be `noexcept` (`NativeDestroyFn`, `phpx_native_gc.h:43`). C++ Native Classes emit `~T() noexcept = default;`, do not receive a `NativeScalarObject<T>` specialization or stack promotion, and always live on the GC heap.
- **`__destruct`**: allowed on C++ Native Classes. It is **not** a C++ destructor but an ordinary PHP method (`void php_<class>::__destruct()`, declared in the stub and implemented in `.cc`), invoked automatically by GC **before** `~T()` (`phpx/src/core/native_gc.cc:62-65,106-128`). The compiler still emits its runtime helper symbols (GC metadata, not PHP method implementations): `__typephp_destructor_state`, `__typephp_finalize_destructor()`, `__typephp_suppress_destructor()`, `_finalize` / `_suppress_finalize`, and descriptor entries; at-most-once execution, `NativeFinalizerChain` exception propagation, and constructor-failure suppression follow existing semantics. Scope: automatic invocation happens only on the GC destruction path; destroying a C++ object outside GC will not trigger PHP `__destruct`.
- **Clone**: C++ Native Classes containing `#[CxxType]` fields (including any parent in the inheritance chain) **forbid clone entirely** and may not declare `__clone()`; virtual clone (`nativeObjectUsesVirtualClone()`, `NativeClassSupportTrait.php:1171-1193`) must also be disabled for these classes so `nativeClone<T>()` / `T(source)` is never emitted. When copying is needed, provide an explicit C++ factory returning a new instance. Ordinary `#[Native]` classes without C++ opaque fields keep their existing clone behavior.
- **Inheritance chains**: Native inheritance chains may not mix kinds — ordinary `#[Native]` classes may only inherit/be inherited by ordinary `#[Native]` classes, and **C++ Native Classes may only inherit/be inherited by C++ Native Classes**. On an all-C++ chain every class emits declarations only; base construction, member initialization, and virtual method implementations are the external `.cc`'s responsibility under C++ rules; the derived dedicated header includes the base dedicated header, while the compiler still emits `__gc_trace`, the `_finalize` chain, and descriptor `destroy` cascading. Mixed chains would collide with compiler-generated `typephp_native_storage_constructor_t` base construction and `nativeClone<T>()`, so they are forbidden.
- **PHP-side aliasing**: C++ Native Class variables are `php_<class> *` (declared with `getNativeStorageType()` in `AssignOpTrait.php:49/310/908` and related paths). PHP assignment, parameter passing, storing into Safe `std::` containers, and subscript reads all perform a **shallow pointer copy** aliasing the same Native Heap / C++ object; methods and PHP-typed property access through any alias affect the same instance, and lifetime is kept alive by GC roots. Forbidding `clone` only forbids creating a new C++ object via deep copy (`nativeClone` / `copyObject`) and does not affect this aliasing.
- **Initialization and destruction order**: C++ constructs members in declaration order and destroys them in reverse order; `.cc` initializer-list ordering, member dependencies (such as `socket(buffer)`), and derived-to-base constructor calls are the developer's responsibility; a wrong order may cause warnings or errors.

## 5. Constant Default Value Specification

Defaults for `#[CxxType]` fields must be **compile-time constant expressions** (scalar literals, constants, constant arithmetic, nested constant arrays), statically evaluable by `ConstantExpressionValidator` (`compiler/src/Transform/ConstantExpressionValidator.php:75`) and `NativeGlobalTypeResolver::evaluateConstantExpression()` (`compiler/src/NativeClass/NativeGlobalTypeResolver.php:193`). Variables, function calls, and runtime expressions are forbidden.

| C++ target category | PHP default | Generated default member initializer |
|---|---|---|
| Scalar / `std::string` | `"hello"`, `0`, `100` | `= "hello"`, `= 0`, `= 100` (assignment form avoids narrowing braces) |
| Sequence container (`std::vector` / `std::list` / `std::deque` / `std::set`) | `["java", "php", "cpp"]` | `{"java", "php", "cpp"}` |
| Fixed array `std::array<T, N>` | `[1, 3, 5]` | `{1, 3, 5}` (element count must equal N) |
| Map container (`std::map` / `std::unordered_map` / `std::ordered_map`) | `["language" => "php"]` | `{{"language", "php"}}` |
| Ordinary C++ class (constructor argument list) | `[0, "", 0.0]` | `my_lib::Widget widget{0, "", 0.0};` (uniform braces; C++ overload resolution picks the constructor) |
| Smart pointer / no default | omitted | `T field;` only |

Additional rules:

1. **Empty list `[]`**: generates `T field{};`, an empty container for container types and value/default initialization for ordinary C++ classes.
2. **Key constraints**: map keys must be `int` or `string` constants matching the target `K`, with a single consistent key type per array (matching `StdContainerTrait::parseStdMapKeyType()`).
3. **List shape**: sequence containers and ordinary C++ classes accept only lists without keys or with consecutive integer keys from 0; map containers require explicit keys; mixed list/map keys such as `[1, "a" => 2]` are rejected.
4. **Nesting**: constant arrays convert recursively, e.g. `["a" => [1, 2]]` → `{{"a", {1, 2}}}`; element types must match the target C++ types.
5. **Where defaults go**: constant defaults are emitted as in-class default member initializers in the dedicated header `<C++ class name>.h`. The `.cc` constructor explicitly initializes only fields depending on constructor arguments or C++ runtime construction (C++ member initializer lists override in-class defaults).
6. **No `typephp_native_initialize_fields__()`**: in-class default member initializers in the dedicated header cover all constant defaults, including ordinary PHP-typed properties. The initializer helper is used only for ordinary `#[Native]` classes, avoiding any reassignment of already initialized opaque fields (which would fail for non-assignable types such as `my_lib::TcpSocket`).
7. **Smart pointers are not built from constant lists**: `std::make_unique` / `std::make_shared` are C++ expressions, not PHP constants, so they belong in the `.cc` initializer list.

### 5.1 Parentheses vs Braces Decision Rule

The compiler does not perform C++ overload resolution and cannot know whether a custom C++ type provides a `std::initializer_list` constructor, so it **does not dispatch on "STL vs non-STL"**. The uniform rule is:

1. **Single scalar default** (any target type) → **assignment form** `T field = <literal>;`, avoiding brace narrowing checks (e.g. `uint8_t myUint8 = 0;`).
2. **Array / list / map constant default** (regardless of whether the target is an STL container, a custom container, an ordinary C++ class, or an aggregate) → **uniform brace initialization** `T field{...};` / `T field{{k, v}, ...};`, leaving overload resolution to C++:
   - `std::vector<std::string> myVector{"java", "php", "cpp"};`
   - `std::map<std::string, std::string> myMap{{"language", "php"}};`
   - `my_lib::Widget widget{0, "", 0.0};` (calls `(int, std::string, float)` when no `initializer_list` constructor exists)
   - a custom container `my_lib::Vector<int> v{1, 3, 5};` naturally hits its `initializer_list` constructor
3. **Parentheses are an explicit exception**, not generated automatically in Phase 1. Only when the developer explicitly needs to bypass `initializer_list` overload selection or brace narrowing checks should an explicit marker (such as `#[CxxCtorArgs]`, Phase 2) emit `= T(args...)`; until then, omit the stub default and write the parenthesized construction in the `.cc` initializer list.
4. A keyed array for an ordinary C++ class is rejected; keyed arrays are only for map-like containers.

The trade-off of uniform braces is that list initialization enables C++ narrowing checks (e.g. `uint8_t{300}` or `float{0.1}` fails; exactly representable constants such as `float{0.0}` are valid). Such cases are diagnosed by the C++ compiler and handled per rule 3.

## 6. Compiler Implementation Points

| Module | Change |
|---|---|
| `CompileTimeAttributeRegistry` / `src/polyfills.php` | Register `CxxInclude` (class-level, string list) and `CxxType` (property-level, type argument); update `CompileTimeAttributeRegistryTest` expectations |
| `Preprocessor.php` | Relax `.stub.php` + `#[Native]`; confirm `isPhpFileForNativeDiscovery()` already covers `.stub.php`; waive PHP type requirement for `#[CxxType]` fields in `parseClassPropertyDef()`; record `cxxType` / `cxxDefault` on `PropertyDef` |
| `NativePropertyTypeLowering` / `Visitor.php` | Handle `#[CxxType]` alongside fixed-width scalar lowering, or record directly in `Preprocessor`; keep ordinary fixed-width fields unchanged |
| `NativeClassSupportTrait::getNativeObjectPropertyCppName()` | Return raw property name for `#[CxxType]` fields; keep `__private_<class>__` prefix for other private fields |
| `NativeClassSupportTrait::genNativeObjectDeclarations()` | Emit a dedicated header `<C++ class name>.h` for C++ Native Classes (`#[CxxInclude]`, C++ field declarations with constant default initializers, constructor/method declarations, `~T() noexcept = default;`); include it from the per-source declaration header |
| `NativeClassSupportTrait::genNativeObjectRuntimeDefinition()` | Keep ordinary `#[Native]` classes unchanged; for C++ Native Classes **do not emit** constructor, `typephp_native_initialize_fields__()`, or method definitions — only compiler-owned GC metadata, `__gc_trace`, and `__destruct` finalizer helper symbols |
| `Translator.php` / `genStubWrappers()` | Emit external C++ ABI declarations for stub Native Class methods; generate and export the C++ Native Class dedicated header |
| Access diagnostics | `PropertyAccessTrait`, `AssignOpTrait`, `CompilerBase` uniformly reject `#[CxxType]` field access from PHP |
| Lifetime and optimizations | Do not emit `NativeScalarObject<T>` specialization for classes with `#[CxxType]` fields, disabling stack promotion and `NativeStackSlot` / `copyObject`; disable `nativeObjectUsesVirtualClone()` and virtual clone; reject `clone` and `__clone()` declarations at AOT time; forbid mixed Native inheritance chains |

## 7. Implementation Phases

- **Phase 1 (minimal closed loop)**: relax stub restrictions; register `#[CxxInclude]` / `#[CxxType]` and emit the C++ Native Class dedicated header (declarations only, no method/constructor implementations); constant defaults (scalar, sequence, map, constructor arguments); opaque access diagnostics; coexistence with PHP-typed properties; basic lifetime constraints.
- **Phase 2**: richer C++ construction expressions; cross-TU reuse and library-mode publishing boundaries; if pure value semantics require it, consider a restricted opt-in for clone based on C++ copyability.

## 8. Related Documents

- [Native Class Object Design](NATIVE_CLASS_OBJECT.md): fixed-width fields and ordinary Native property semantics.
- [Mixed C++/PHP](MIXED_CPP_PHP.md): existing `.stub.php` mechanism for external C++ symbols.
- [AOT and PHP Incompatible Features Checklist](INCOMPATIBLE_PHP_FEATURES.md): current `.stub.php` and `#[Native]` boundary (to be updated when implemented).
