# Native Enum（原生枚举）

原生枚举适合只在 TypePHP 静态编译代码中使用的状态、指令和协议类型。加上 `#[Native]` 后，枚举按值传递，不注册到 ZendVM。需要在 PHP 数组、反射或动态调用中保留枚举对象时，请使用普通枚举。

```php
#[Native]
enum Status: string
{
    case Pending = 'pending';
    case Finished = 'finished';

    public function isFinished(): bool
    {
        return $this === self::Finished;
    }
}

function describe(Status $status): string
{
    return match ($status) {
        Status::Pending => '等待中',
        Status::Finished => '已完成',
    };
}

function main(): void
{
    $status = Status::from('finished');
    echo describe($status);
    echo $status->name;
    echo $status->value;
}
```

## 类型和空值

纯枚举只有 `name`。以整数或字符串为关联值的枚举还可以读取 `value`，并通过 `from()` 和 `tryFrom()` 查找枚举项。相同关联值不能让两个不同的枚举类型互换。禁止修改枚举项、创建实例和克隆。

`from()` 找不到值时抛出 `ValueError`。`tryFrom()` 返回可空的枚举值。函数签名可以使用 `?Status`，调用方可以先判空，也可以用 `?->` 或 `??` 处理空值。传给 `from()` 和 `tryFrom()` 的参数必须与关联值类型一致。已知的类型错误在编译阶段报告，动态输入类型不符会抛出 `TypeError`。

```php
$status = Status::tryFrom($input);
if ($status !== null) {
    echo $status->name;
}
```

Native Class 可以保存原生枚举实例属性和静态属性。遵循 TypePHP 的属性零值规则，没有显式初始值时为空，`isset()` 返回 false，不隐式选择第一项。只有可空声明允许显式写入 null。直接读取空值的枚举属性会抛出 `Error`，向非空参数传入空值会抛出 `TypeError`。

## ZendVM 边界

原生枚举仅在 AOT 代码内流转。禁止隐式装箱、退化为 `mixed` 或 `object`、写入 PHP 数组或 Zend Class 属性、传给动态调用或导出为 Zend 函数签名。包含原生枚举的容器也受此约束。编译器无法证明安全时，应报告编译错误。

普通类中也可以声明接收或返回原生枚举的方法。这些方法只能由 AOT 代码直接调用，不会注册到 ZendVM，`method_exists()` 看不到它们。普通类的构造函数和属性不能使用原生枚举。

跨边界时显式提取关联值或名称，输入时再按具体枚举类型查找。

```php
$data = ['status' => $status->value];
$status = Status::from($data['status']);
```

## 容器与遍历

```php
$states = Status::cases();
$byName = std::map<string, Status>();
foreach ($states as $state) {
    $byName[$state->name] = $state;
}
echo $byName['Finished']->value;
```

`Status::cases()` 按声明顺序返回 `std::vector<Status>`。可以在分支或循环中接收结果、给同类型局部变量重新赋值，或在 `unset($states)` 后再次绑定。还可以直接传给参数类型匹配的函数，或从显式声明相同返回类型的原生函数返回。

```php
#[Native]
function statuses(bool $all): std::vector<Status>
{
    return $all ? Status::cases() : std::vector<Status>([Status::Finished]);
}
```

直接遍历 `Status::cases()` 时，编译器使用连续编号，无需分配临时容器。`count(Status::cases())` 可以直接使用声明中的项数。

```php
foreach (Status::cases() as $index => $state) {
    echo $index, ' ', $state->name, "\n";
}
```

Vector、定长 Array、Map 和 OrderedMap 可以保存原生枚举值。它们使用 C++ 存储，不需要注册 GC 根。只有保存 Native Object 的容器才称为 [Native Container](GLOSSARY.md)。原生枚举不能用作 Map 的键，可以用 `name` 或 `value` 作为键。

## 第一版限制

- 直接使用具体枚举类型或其可空形式声明函数参数和返回值。不能通过 `UnitEnum`、`BackedEnum` 或其他接口变量传递原生枚举。
- 不支持动态枚举项名称、动态方法名、将方法转成 Zend Closure、通过 PHP 全局变量或函数内的静态局部变量保存原生枚举。需要共享状态时请使用 Native Class 静态属性。
- 保存原生枚举的 Std 容器可以传给类型匹配的参数，不能作为装箱容器返回。
- 使用同一枚举的枚举项作为 `switch` 标签，不能重复。需要在分支中计算表达式时，可用 `match`。

## 编译器设计

- 复用普通枚举的名称解析、常量求值、关联值类型和重复值检查。每种原生枚举生成独立的 C++ `enum class`，与 Native Object 的指针和 GC 布局分开。
- 编号从 1 开始，0 表示空值。最多 255 项使用 `uint8_t`，最多 65535 项使用 `uint16_t`，更大的枚举使用 `uint32_t`。编号不暴露给 PHP 代码。负数、稀疏整数和字符串不影响宽度。
- 名称和关联值与编号分开存储。访问字符串时复用项目的字面量机制，进程级静态表不得持有请求内的字符串指针。整数反查生成 C++ `switch`。字符串反查按声明顺序比较完整字节，包括内嵌的 NUL。
- 局部变量、参数、返回值和方法接收者均按值传递。相等性比较直接比较同一类型的编号。只有确定所有分支均为静态枚举项且不改变求值顺序时，才可把 `match` 降为 `switch`。
- 生成声明必须在使用它的编译单元中可见。禁止生成 Zend 的类注册、对象处理器和方法包装器。普通枚举仍使用原有 Zend 实现。
