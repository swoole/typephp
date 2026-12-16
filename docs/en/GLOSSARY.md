# TypePHP glossary

[简体中文](../zh-cn/GLOSSARY.md) · [Documentation index](README.md)

**Class refers to a declaration. Object refers to an instance.** To classify a class or object, check its Zend registration and storage. To classify a container, check its underlying storage and element type. The call mechanism is a separate question.

## Classes and objects

| Term | Meaning in TypePHP |
| --- | --- |
| **Native Class** | A class declared with `#[Native]`. The compiler generates a fixed-layout C++ type accessible only to TypePHP AOT code. It has no `zend_class_entry` in the Zend class table. |
| **Native Object** | An instance of a Native Class. Generated code passes its identity as a typed C++ pointer. It has no `zval` representation and cannot enter a Zend Array, PHPX Box or `mixed` value. Older documents also call it a **Native Class Object**. |
| **Zend Class** | A class registered with the Zend Engine through a `zend_class_entry`. This includes ordinary TypePHP classes, classes declared in PHP scripts and PHP classes registered by extensions. |
| **Zend Object** | An instance of a Zend Class, represented by a `zend_object`. PHPX can hold it in a `php::Object` or `php::Var`. PHP's `object` type refers to these instances. |

Given `#[Native] class Point {}`, `Point` is a Native Class and `new Point()` creates a Native Object. Given `class User {}`, `User` is a Zend Class and `new User()` creates a Zend Object. Both declarations can appear in the same AOT source file.

## Containers and arrays

**Native Container refers exclusively to a container of Native Objects. Zend Arrays are excluded.** For a map, check the value type. For a nested fixed array, check the innermost element type. The compiler determines the type, so the classification holds even when the container starts empty or has been cleared.

| Term | Meaning in TypePHP |
| --- | --- |
| **Std Container** | One of TypePHP's four C++ containers, corresponding to `StdArray`, `StdVector`, `StdMap` and `StdOrderedMap`. Supported elements include scalars, Zend Objects and Native Objects. |
| **Native Container** | The subset of Std Containers that store Native Object pointers directly. The owner registers a container GC root. AOT functions and methods with matching parameter types access the same container by C++ reference. |
| **Zend Array** or **PHP array** | PHP's `array`, backed by a `zend_array` and wrapped by PHPX as `php::Array`. It stores elements as `zval` values and follows PHP copy-on-write semantics. |
| **Typed PHP Array** | A Zend Array with a `StdList` or `StdDict` key and value contract. The annotation preserves the underlying PHP array storage. |
| **PHPX Box** | A mechanism for carrying a C++ value in a Zend resource. Ordinary local Std Containers and high-precision numbers can use a Box. A Native Container cannot be boxed. |

Using the `Point` and `User` declarations above, the same map factory can produce different kinds of containers.

| Expression | Classification | Reason |
| --- | --- | --- |
| `std::map(Type::String, Point::class)` | Native Container, a kind of Std Container | Native Object values |
| `std::map(Type::String, User::class)` | Ordinary Std Container | Zend Object values |
| `std::map(Type::String, Type::Int)` | Ordinary Std Container | Integer values |
| `std::array(Point::class, 4)` | Native Container, a kind of Std Container | Fixed array of Native Objects |
| `std::list(Type::Int)`, `std::dict(Type::Str, Type::Int)` | Typed PHP Array, a kind of Zend Array | PHP array storage |
| `[new User()]`, `[]` | Zend Array | Ordinary PHP array |

## Properties and scope

```php
#[Native]
class Registry
{
    public int $id;
    public static int $count = 0;
    public static array $events = [];

    #[StdMap(Type::String, Point::class)]
    public static $points;
}
```

- An **Instance Property** belongs to one instance. Each `Registry` instance has its own `$id`.
- A **Static Property** belongs to its declaring class. On a Native Class, the class and property name identify a shared AOT symbol for the request. It takes no space in instances and has no entry in the Zend property table or `$GLOBALS`.
- **The property owner and the value type are independent.** `Registry::$count` holds an integer, `Registry::$events` holds a Zend Array and only `Registry::$points` is a Native Container. ZendVM cannot access any of the three slots directly.

## Runtime and calls

| Term | Meaning |
| --- | --- |
| **AOT** (Ahead-of-Time) | TypePHP translates source to C++ and compiles it to machine code before execution. AOT code can use both Native Classes and Zend Classes. |
| **Zend Engine / ZendVM** | The Zend Engine provides PHP types, class tables, memory management and other runtime facilities. ZendVM is its virtual machine for executing PHP opcodes. |
| **PHPX** | The C++ runtime library used by TypePHP. It provides PHP value wrappers, Zend interfaces, Std Containers and Native GC. |
| **Native Call** | A direct call from AOT code to a compiled function or method implementation. A method on an ordinary Zend Class can also use this path. |
| **Zend Call** | A function, method or callback invocation through Zend's calling mechanism. Arguments and return values must use representations that Zend supports. |
| **Native Scalar** | A scalar stored directly as `php::Int`, `php::Float` or `php::Bool`. A container of these values still qualifies as an ordinary Std Container or a Zend Array according to its storage. |
| **zval / php::Var** | A `zval` is Zend's tagged value. PHPX uses the C++ type `php::Var` to hold dynamic PHP values. |

## Ownership and lifetime

| Term | Meaning |
| --- | --- |
| **RC / Zend GC** | Zend uses reference counting for values such as strings, arrays and objects. Its cycle collector handles unreachable reference cycles. |
| **COW** (Copy-on-Write) | PHP arrays assigned by value can share storage until a write requires separation. |
| **Native Heap / Native GC** | The Native Heap holds heap-allocated Native Objects. Native GC traces pointers from roots and reclaims unreachable objects. |
| **GC Root** | A starting point for tracing. A Native Object pointer slot can be a root. A Native Container registers a root that traces its current elements. The request owns the static property slot itself. |
| **RINIT / RSHUTDOWN** | PHP extension request initialization and shutdown. Static Native Containers register fresh roots for each request. The module clears keys and values after `php::request_shutdown()` returns. A PHP-FPM worker can reuse the containers and retain some capacity. |

## Further reading

[Object storage and passing](OBJECT_STORAGE_AND_PASSING_MODELS.md) · [Native Classes](NATIVE_CLASS_OBJECT.md) · [Std Containers](STD_CONTAINERS.md) · [Typed PHP arrays](TYPED_ARRAYS.md) · [Type annotations](TYPE_ANNOTATIONS.md) · [Native types](NATIVE_TYPES.md)
