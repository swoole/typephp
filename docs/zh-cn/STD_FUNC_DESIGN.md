# 强类型函数与闭包

`std::func<(string): int>` 表示接收一个字符串、返回一个整数的函数。编译器根据签名检查赋值、传参、返回值和调用。开发者通常只需在函数或方法的接口上写出签名。

## 使用闭包

```php
function measure(std::func<(string): int> $fn, string $text): int
{
    return $fn($text);
}

function makeMeasure(): std::func<(string): int>
{
    return fn(string $s) => strlen($s);
}

function main(): void
{
    $length = makeMeasure();
    echo measure($length, 'abc');              // 3
    echo measure(fn($s) => strlen($s), 'abcd'); // 4
}
```

用箭头函数或匿名函数创建强类型函数。已有的同签名值可以直接赋值、传递或返回。零参数写 `()`，无返回值写 `void`，例如 `std::func<(): void>`。

`std::func` 只表示类型，没有构造函数。字符串函数名、数组形式的 callable、可调用对象和具名函数的一等可调用写法（如 `strlen(...)`）都不能初始化它。需要调用具名函数时，可以用 `fn(string $s) => strlen($s)` 明确约定接口。

## 推断签名

```php
$log = function (int $id, string $name) {}; // (int, string): void
$size = fn(string $s) => strlen($s);        // (string): int
$identity = fn($x) => $x;                  // 普通动态 Closure
```

1. **参数**优先采用显式声明。已知目标签名时，可以补全省略的参数类型。例如上面的 `measure` 将 `$s` 确定为 `string`，闭包体也按此类型检查。参数数量和 `&` 必须写对。缺少参数类型且没有目标签名时保留动态闭包，不根据后续调用猜测类型。
2. **返回值**优先采用显式声明，并检查函数体。省略声明时，所有正常结束的路径都不返回值（包括空函数体和 `return;`）则推断为 `void`。所有正常路径都返回同一已知类型时，采用该类型。抛出异常的路径不参与合并。若所有路径都抛出异常，则无法推断返回类型。
3. **无法确定返回类型**时，强类型上下文要求显式声明。分支返回不同类型时可以显式声明 `mixed`。部分路径没有返回值时，还需补全返回语句。禁止把未知签名自动当作 `mixed` 或 `void`。

对签名不含 Native Class 的回调，用 `if`、三元表达式或 `match` 选择回调时，能确定各分支签名相同，编译器就会保留签名，包括引用参数。已知签名冲突会在编译时报错。没有指定目标签名且有分支类型未知时，结果按动态值处理。如果所有赋值都是参数个数和引用位置一致的闭包，按位置调用时仍可回写引用参数。需要强类型调用时，用 `$fn->toStdFunc<(int &): void>()` 等方法显式校验并恢复签名。

回调签名与变量是否已经赋值需要分开判断。例如循环可能一次也不执行。含 Native Class 的回调不能退化为动态值。编译器无法确认局部回调已赋值时会拒绝读取。可以用三元表达式、`match` 或 `??` 选择同签名回调。对空的原生回调属性，`isset` 返回 `false`，`empty` 返回 `true`，`??` 选择右侧回调。详见[泛型边界审查](GENERIC_AUDIT.md)。

## 赋值和传递

```php
$fn = function (int $a, string $b) {};
$fn = function (int $id, string $name) {}; // 可以，参数名不同
$fn = function (int $a) {};                // 编译错误，缺少一个参数
$fn = function (int &$a, string $b) {};    // 编译错误，引用标记不同
$fn = fn(int $a, string $b) => $a;         // 编译错误，返回 int
```

局部变量首次获得强类型函数时确定签名。后续赋值、分支合流、函数传参和返回值都要求签名完全一致。签名包含参数数量、按顺序排列的参数类型、每个参数的引用标记和返回类型。参数名、捕获的变量和函数体不参与比较。

函数可以把收到的回调直接返回，也可以把形参改为另一个同签名回调。重新赋值只影响当前函数内的形参，调用方仍持有原来的闭包。

比较签名时不做隐式转换、协变或逆变。`mixed` 只能与 `mixed` 匹配，`void` 只能与 `void` 匹配。调用时按位置传参，`mixed` 形参可以接收不同的 PHP 值。编译器按返回类型检查后续表达式。

## 让回调修改原变量

在需要修改的参数类型后加 `&`。下面的回调会同时修改编号、姓名和启用状态。

```php
<?php
function apply(std::func<(int &, string &, bool &): int> $fn): void
{
    $id = 1;
    $name = 'Alice';
    $active = false;
    $result = $fn($id, $name, $active);
    var_dump($id, $name, $active, $result);
}

function main(): void
{
    apply(function (int &$id, string &$name, bool &$active): int {
        $id++;
        $name = 'Bob';
        $active = true;
        return $id;
    });
}
```

程序依次输出 `2`、`"Bob"`、`true` 和 `2`。签名里的 `int &` 要和实现里的 `int &$id` 对应。调用时直接写 `$fn($id, $name, $active)`，编译器会根据签名传递引用。也可以混合使用两种参数，例如 `std::func<(int &, string): void>` 只有第一个参数按引用传递。

引用参数支持 `int`、`string`、`float`、`bool`、`array` 和 `mixed`。实参必须可写，不能传常量或计算结果。固定类型的对象、流、Box 和 Std 容器不能作为引用传入，即使形参写成 `mixed &` 也一样。

## 从动态值恢复签名

```php
$fn = fn(int $id, string $name) => $name;
$array = ['fn' => $fn];

$value = $array['fn']; // var
$read = $array['fn']->toStdFunc<(int, string): string>();
echo $read(1, 'Alice'); // Alice

$read('1', 'Alice'); // 编译错误，首个参数必须是 int
```

将强类型函数写入 PHP 数组，或通过 `var`、`mixed`、`object`、`callable`、`Closure` 传递时，接收方失去静态签名。原变量 `$fn` 的签名不受影响。动态值不能直接传给要求 `std::func` 的接口。

`toStdFunc` 显式检查当前值，并返回指向同一闭包的强类型值。它保留捕获状态，不调用闭包、不转换参数，也不修改原数组。后续替换数组元素不影响已恢复的值。

| 情况 | 处理 |
| --- | --- |
| 静态已知的签名冲突、非法目标签名或确定不是闭包的值 | 编译错误 |
| 动态值不是匿名闭包、缺少完整签名或签名不匹配 | 转换时抛出 `TypeError` |
| 实际签名与目标完全相同 | 转换成功，后续调用无需重复比较签名 |

例如，若上面的数组元素在运行时换成了 `fn(int $id, string $name) => $id`，转换便会因为返回类型为 `int` 而失败。无需等到第一次调用才发现问题。

## 把回调保存在对象里

```php
<?php
class FnObject
{
    public std::func<(string, int): bool> $check;
}

function main(): void
{
    $handlers = std::map<int, FnObject>();
    $item = new FnObject();
    $item->check = fn(string $s, int $n): bool => strlen($s) === $n;
    $handlers[1] = $item;

    $check = $handlers[1]->check;
    var_dump($check('ok', 2)); // bool(true)
}
```

如果一组回调都要接收相同的参数、返回相同的类型，可以把签名写在类属性上。上面的 Map 只存放 `FnObject` 对象。取出 `$check` 后，编译器仍然知道它接收字符串和整数，返回布尔值。也可以直接写 `($handlers[1]->check)('ok', 2)`。

Zend Class 和 Native Class 都支持 `std::func` 实例属性和静态属性。先给属性赋值，再调用回调。编译器能确定签名时，匹配就直接写入，不匹配就报编译错误。从 PHP 数组或 `mixed` 变量取出的回调会在写入时检查。检查失败会抛出 `TypeError`，原值不变。

回调属性默认是空的。用 `isset($item->check)` 判断是否已经绑定回调。空回调的 `isset()` 返回 `false`，`empty()` 返回 `true`。可以用 `??` 选择备用回调。直接调用空回调会抛出 PHP `Error`，可以用 `catch (Error $e)` 捕获。

`unset($item->check)` 或 `$item->check = null` 会清除绑定，保留属性的签名。之后仍可以绑定签名相同的回调。原先复制到 `$check` 的回调仍然可用。静态属性遵循相同规则。

TypePHP 不支持泛型嵌套。不能直接写 `std::map<int, std::func<(string, int): bool>>`，也不能在 `std::func` 的参数或返回值中写标准容器类型。多维数组用 `std::array<int, [3, 4]>` 指定各维长度。

属性签名在继承时必须保持一致。不能对回调属性绑定引用、定义属性钩子或声明默认值。

Zend Class 支持用 `$obj->$name` 写入回调。写入处理器会按实际属性检查签名。Zend 静态属性没有实例写入处理器，外部 PHP 代码或反射可以直接替换其中的闭包，因此 TypePHP 读取静态回调时会再次校验签名。Native Class 只支持具名属性。

## 用类名约束回调

参数和返回值都能写类名。例如 `std::func<(User): User>` 接收一个用户对象，返回一个用户对象。赋值时，两边声明的类名必须一致。调用时可以传入子类实例。类名按当前命名空间和 `use` 别名解析。

下面的回调同时接收原生对象和普通 PHP 对象。

```php
class Options { public int $offset = 1; }

#[Native]
class Item { public int $id = 41; }

#[Native]
class Handler {
    public std::func<(Item, Options): int> $read;
}

function main(): void {
    $handler = new Handler();
    $handler->read = fn(Item $item, Options $opts): int => $item->id + $opts->offset;
    echo ($handler->read)(new Item(), new Options()); // 42
}
```

如果签名只涉及 Zend Class 和普通 PHP 类型，Zend Class 和 Native Class 都能保存这个回调。将它存入 PHP 数组后，可以用 `toStdFunc` 恢复签名。恢复时会核对每个类名，`object` 不能代替指定的类。

只要参数或返回值中出现 Native Class，这个回调就只能在 TypePHP 编译的代码中使用。可以把它存到 Native Class 的属性，或通过同签名的函数参数和返回值传递。编译器直接检查签名，无需在运行时再次比对。不能将它放入 Zend Class 的属性或方法签名，也不能通过 PHP 数组、`mixed` 或 `toStdFunc` 传递。保存或转发的此类回调只支持按值捕获普通 PHP 值，原生对象需通过参数传入。直接写在容器算法中的[编译期内联闭包](STD_CONTAINERS.md#编译期内联闭包)也可以按值捕获原生对象。

## 容器内联闭包、强类型回调和线程入口

直接写出闭包只说明编译器能看到闭包体。能否使用定宽签名取决于执行位置和数据传递方式。

| 使用位置 | 编译及调用方式 | 定宽形参和返回值 |
| --- | --- | --- |
| `filter()`、`map()`、`reduce()`、`sort()` 的直接内联闭包 | 当前调用内生成局部 C++ lambda，算法同步调用，闭包不会逃逸 | 按[容器算法的规则](STD_CONTAINERS.md#显式指定位宽)允许。必须能内联，否则编译失败。 |
| `std::func` 或先保存再传入的闭包 | 可保存、转发或返回，普通回调可能经 Zend 调用，含原生类的签名走原生路径 | 均禁止。即使某次调用能优化为 C++ 直接调用，签名规则也不变。 |
| `std::thread(fn(...) => ...)` | 编译器识别的线程创建语法。直接写出的闭包体编译成独立的线程入口，在新线程的独立 PHP 请求中执行 | 禁止。入口参数、捕获和结果遵守跨线程传值规则。 |

`NativePropertyTypeLowering` 暂存算法闭包各位置的存储类型，按 `int` 或 `float` 检查表达式。`StdContainerAlgorithmTrait` 核对接收者、元素类型和回调签名。`ClosureGenerator` 生成局部 lambda，定宽签名不能退回 Zend Closure。容器算法仍可复用签名匹配的 `std::func`，拒绝无法静态确定签名的 PHP 可调用值。

## 语法边界

- 参数类型支持 `int`、`float`、`bool`、`string`、`array`、`object`、类名和 `mixed`。返回值另支持 `void`。
- 标准容器不支持将 `std::func` 作为元素类型。`std::map<int, Closure>` 只约束值为闭包，允许不同签名的闭包共存。取出后可用 `toStdFunc` 校验签名。
- 只支持固定参数。排除默认值、可变参数、引用返回、生成器、可空类型和嵌套泛型签名。回调参数本身不能按引用传递、设为可选参数或提升为属性。
- 泛型语法限于内置 Std 容器、`std::func` 类型及其对应的七个转换关键词方法。不支持用户自定义泛型。

## 编译器与 PHPX 的职责

**编译器**负责推断和检查签名，在声明缓存和库 stub 中保留完整的参数及返回签名。局部闭包若能直接编译为 C++ 调用，就不必为类型恢复创建 Zend 对象。需要生成 Zend Closure 时，编译器把已经验证的签名交给 PHPX，包括从上下文和函数体推断出的类型。

含 Native Class 的签名使用 `std::function`，原生对象参数和返回值直接使用指针。写入属性和转发同签名值都不需要 PHPX 比对签名。调用前检查保存的回调是否为空，避免 C++ 抛出 `std::bad_function_call`。Zend 回调属性的默认值直接放在属性槽中，用 `IS_NULL` 表示，不分配 Closure。以下 `arg_info` 和 `type_id` 规则只适用于 Zend Closure。

**PHPX** 使用 Zend 的 `arg_info` 保存参数、引用标记和返回类型。零参数函数也有返回类型。未声明类型与显式 `mixed` 不同。同一 AOT 闭包表达式的所有实例共享只读签名，捕获的变量仍由各实例分别持有。无捕获闭包也可以恢复类型。

### 精确匹配签名

PHPX 为固定签名生成 64 位 `type_id`。返回类型和每个参数各占 4 位。参数的低 3 位表示类型，最高位表示引用。类型码从 1 开始，0 留给无法编码的签名。编码包含顺序，既不依赖项目注册顺序，也没有哈希碰撞。

| 签名来源 | 转换时的检查 |
| --- | --- |
| 不含类名且最多 15 个参数的 PHPX 闭包 | 检查闭包来源、参数数量和固定签名约束，再比较两个 ID |
| 包含类名或超过 15 个参数的 PHPX 闭包 | 按顺序比对完整 Zend 类型和引用标记 |
| 普通 PHP 匿名闭包 | 要求完整的类型声明，按顺序比对 Zend 签名 |

PHPX 把 ID 存在自己分配的签名前缀中。读取前先确认这是 PHPX 创建的内部匿名闭包。普通 PHP 函数和方法的一等可调用对象不能通过转换绕过初始化限制。参数默认值、可变参数、生成器和引用返回值均不参与恢复。转换成功后保留原闭包的所有权，后续调用仍执行正常的参数和返回值检查。
