# Std 泛型

TypePHP AOT 源文件支持内置容器和回调签名的泛型写法。直接交给 ZendVM 或 OPcache 的 PHP 文件继续使用 PHP 语法。六种容器统一使用显式泛型。初始化列表中的元素用于检查类型，不能省略类型实参。

泛型名称必须紧贴左尖括号 `<`。写成 `std::map<string, int>`，名称与 `<` 之间不能有空格、换行或注释。尖括号内可以留空格。

[C++ Std 容器](STD_CONTAINERS.md)支持定宽存储。例如 `std::map<uint16, float32>` 的键使用无符号 16 位整数，值使用单精度浮点数。`float32` 只能用作值。`std::list` 和 `std::dict` 不支持定宽类型。参数和返回值必须匹配完整的容器类型，开发者须自行保证数值转换的范围、符号和精度。

## 泛型的使用范围

先看容器或回调中有没有 Native Class，再看值是否要经过 ZendVM。下面的「属性」包括实例属性和静态属性。「参数」和「返回」指具名函数及方法中可静态解析的 AOT 调用。术语见[术语表](GLOSSARY.md)。

| 类型 | 局部变量与传参 | 返回 | Zend Class 属性 | Native Class 属性 | 从动态值恢复 |
| --- | --- | --- | --- | --- | --- |
| 普通 Array、Vector、Map、OrderedMap | 持有 Box，传参共享内容 | 共享 Box | Box | 直接持有 C++ 字段 | 四个对应的 Box 转换方法 |
| 含 Native Object 的上述四种容器 | 局部容器登记 GC 根，按 C++ 引用传参 | Native 函数和方法按值返回 | 禁止 | 直接持有 C++ 字段 | 禁止 |
| List、Dict | Zend Array，按值写时复制，允许显式 `&` | 写时复制 | Zend Array | Zend Array | 检查实际键和值 |
| 只含 PHP 值和 Zend Class 的 Func | 保留静态签名 | 同签名 | Closure | Closure | `toStdFunc` 校验并恢复 |
| 参数或返回值含 Native Class 的 Func | 只在 AOT 中传递 | 同签名 | 禁止 | 原生回调字段 | 禁止 |

- **看元素类型，不看持有者。** Native Class 持有的 `std::vector<int>` 仍是普通 Std 容器。只有存放 Native Object 的四种 C++ 容器才叫 Native Container。List 和 Dict 都不能保存 Native Object。
- **看声明，不只看存储。** `std::list<int>` 和 `std::dict<int, int>` 都用 Zend Array，但只有前者能省略键追加。`std::vector<User>` 与 `std::vector<Admin>` 不能互换，即使 `Admin` 继承 `User`。单个元素或回调实参可以是声明类的子类实例。
- **看传递方式。** Native Container 传参时借用原容器。`#[Native]` 函数和 Native 类的方法可以[按值返回容器](NATIVE_CLASS_OBJECT.md#92-容器按值返回)，元素保持对象身份。签名中含 Native Class 的回调可以通过同签名的 AOT 函数返回。这类回调只允许按值捕获普通 PHP 值，需要的原生对象通过参数传入。Zend Class 和接口的方法签名都应禁止此类回调。
- **不嵌套。** 容器、回调的类型实参都不能再写泛型。多维定长数组写维度列表。需要一组同签名回调时，用类属性承载签名，再把该类的实例放入容器。类本身也要符合上表的存储限制。

## 什么时候检查类型

| 场景 | 检查依据 | 不匹配时的处理 |
| --- | --- | --- |
| 声明、继承、已知类型传参和返回 | 容器种类、键值类型、类和完整形状，或回调参数顺序、引用位置和返回类型 | 编译错误 |
| 数组字面量初始化 | 逐项检查已知键、值和维度 | 编译错误 |
| 运行时从普通 PHP 数组构造 | 只求值一次，逐项检查实际键和值 | 类型错误抛 `TypeError`，Vector 或 Array 的结构、长度错误抛 `ValueError` |
| 从已有 Box 恢复或复制 | 校验完整容器类型 | 动态不匹配抛 `TypeError` |
| 从动态 Closure 恢复，或写入已声明回调属性 | 静态能证明时直接赋值，否则检查完整签名 | 已知冲突编译报错，动态冲突抛 `TypeError` 并保留原值 |
| 含 Native Class 的回调 | 必须在编译期证明签名匹配 | 无法证明就拒绝，不能退化成 Zend 调用 |

容器的键和值都按声明严格检查。与 [PHP 严格类型规则](https://www.php.net/manual/zh/language.types.declarations.php#language.types.declarations.strict)一致，允许将整数写入浮点元素，存储结果为 `float`。反过来，即使 `1.0` 没有小数部分，也不能写入 `int` 元素。字符串、布尔值和高精度数值需要显式转换。键不会自动转换。

```php
$points = std::vector<float>([1, 2.5]);
$points[] = 3;          // 保存 3.0
$counts = std::map<string, int>();
$counts['3'] = 1;       // 正确
$counts[3] = 1;         // 编译错误，键必须是 string
$counts['3'] = '10';    // 编译错误，值必须是 int
```

这条规则适用于单个元素。`std::vector<int>` 不能代替 `std::vector<float>` 参数。通过 Zend Class 的具名属性或函数返回值读写 Box 容器时，接收者只求值一次，操作完成前保留原 Box。详见[泛型边界审查](GENERIC_AUDIT.md)。PHP 本身的语法限制见[兼容性清单](INCOMPATIBLE_PHP_FEATURES.md)。

## 创建容器

```php
$grid = std::array<int, [3, 4]>();
$grid[2][3] = 42;
$words = std::vector<string>(['hello', 'world']);
$samples = std::vector<float>(1024);
$counts = std::map<string, int>(['hello' => 1]);
$labels = std::orderedMap<int, string>([]);
$ids = std::list<int>([10, 20]);
$scores = std::dict<string, int>();
```

显式指定类型后，变长容器允许空初始化。非空列表逐项检查声明的类型。`std::vector<float>(1024)` 的初始长度为 1024。映射和字典的键限 `int` 和 `string`。类名按所在命名空间及 `use` 别名解析。

容器的动态元素类型写 `any`，也接受 `var`。回调签名中的动态类型写 `mixed`。具体类名可以作为元素类型。完整清单见[支持的元素类型](STD_CONTAINERS.md#支持的元素类型)。

泛型不能嵌套。多维数组使用维度列表，例如 `std::array<int, [3, 4]>`。六种容器都不支持将 `std::func` 作为元素类型。例如，`std::map<int, std::func<(string): int>>` 无法编译。可以用 `std::map<int, Closure>` 保存闭包，取出后用 `toStdFunc` 检查并恢复签名。

## 从已有值转换

```php
$input = ['ids' => [1, 2], 'counts' => ['a' => 3]];
$ids = std::list<int>($input['ids']);
$counts = std::dict<string, int>($input['counts']);

// 关键词方法可以直接接在数组下标之后
$other = $input['ids']->toStdList<int>();
$stats = $input['counts']->toStdDict<string, int>();
```

两种写法使用相同的转换逻辑。来源表达式只执行一次。已知同类型的 list 或 dict 直接共享数组并保留写时复制。普通数组按实际键和值逐项检查，失败时抛出 `TypeError`。直接写在泛型构造中的数组字面量由编译器逐项检查。

如果数组元素存放的是已有的 PHPX Box，可用 `$items = $boxes['items']->toStdVector<int>();` 恢复容器。局部变量持有该 Box，替换原数组元素后仍可访问。四种 Box 恢复方法见[容器转换关键词方法](COMPILE_TIME_FUNCTIONS.md#std-容器转换关键词方法)。

## 从数组和 Box 创建独立容器

```php
$data = [10, 20];
$items = std::vector<int>($data);
$pair = std::array<int, 2>($data);
$byIndex = std::map<int, int>($data);
$sorted = std::orderedMap<int, int>($data);

$copy = std::vector<int>($items);
$copy[0] = 99;
var_dump($items[0], $copy[0]); // int(10), int(99)
```

向量和定长数组只接受满足 `array_is_list()` 的 PHP 数组，定长数组还会逐层检查长度。映射按实际键类型逐项检查，list 只能用于整数键映射。运行时空数组也满足 `array_is_list()`。要创建空的字符串键映射，使用无参构造或显式空字面量 `std::map<string, int>([])`。元素类型错误抛出 `TypeError`，list 结构或长度不符抛出 `ValueError`。

从已有 Box 构造时，`std::vector<int>($box)` 校验类型并复制内容。需要修改原容器时用 `$box->toStdVector<int>()`。详见[运行时初始化](STD_CONTAINER_INITIALIZATION.md)。

## 区分赋值、共享和复制

下面假设 `$v` 是普通 Vector 局部变量，`identity` 按原样返回传入的 `std::vector<int>`，`$box` 是已经持有这个向量的动态 Box。

| 操作 | 结果 | 后续追加是否影响原向量 |
| --- | --- | --- |
| `$a = $v;`，首次给局部变量赋值 | 共享原向量 | 是 |
| `$dst = $v;`，目标已是同类型 Vector | 重新绑定目标，指向原向量 | 是 |
| `$array = (array) $v;` | 普通 PHP 数组 | 否 |
| `$b = identity($v);` | 同一 Box 上的强类型向量 | 是 |
| `$c = $box->toStdVector<int>();` | 校验并持有原 Box | 是 |
| `$d = std::vector<int>($v);` | 独立容器，复制元素 | 否 |

复制容器不会递归克隆对象。替换元素与修改元素所指对象是两件事。List 和 Dict 采用 PHP 写时复制，从普通数组转换时会解除元素引用。详见[容器存储](TYPE_ANNOTATIONS.md)和[强类型 PHP 数组](TYPED_ARRAYS.md)。

## 维度与存储

`array` 的维度从外到内排列。`[3, 4]` 表示 3 行 4 列。`[4, 3]` 和 `[12]` 均不匹配。单维的 `16` 和 `[16]` 等价。长度限非负整数字面量，维度列表不能为空，显式初始化必须匹配每一层长度。多维容器统一用维度列表表达，不允许嵌套泛型类型实参。

前四种容器遵循 [Std 容器](STD_CONTAINERS.md) 的存储规则。`list` 和 `dict` 沿用[强类型 PHP 数组](TYPED_ARRAYS.md)的 Zend Array 存储、写时复制和引用限制。`list` 允许整数键和追加，`dict` 要求显式键。

## 参数、属性和返回值

```php
function append_id(std::list<int> &$ids, int $id): void
{
    $ids[] = $id;
}

function names(): std::vector<string>
{
    return std::vector<string>(['Alice', 'Bob']);
}

#[Native]
class Registry
{
    public static std::map<string, int> $counts;
}

function main(): void
{
    $ids = std::list<int>();
    append_id($ids, 7);
    $users = names();
    $users[] = 'Carol';
    Registry::$counts['users'] = count($users);
    var_dump($ids[0], Registry::$counts['users']);
}
```

Zend Class 和 Native Class 都会自动初始化容器属性。每个新对象都有自己的容器，静态属性在同一请求内共享。Vector、Map、OrderedMap、List 和 Dict 默认有 0 个元素。Array 保留声明的长度，例如 `std::array<int, 3>` 初始就有 3 个元素。

空容器已经可以使用，因此 `isset()` 返回 `true`。要判断容器里有没有元素，用 `empty()` 或 `count()`。

- 参数和属性直接使用泛型类型，无需另写 `array` 或 `box`。属性读写和 Native Class 静态属性的清理沿用现有规则。
- 具名函数和方法的各条正常路径必须显式返回匹配类型。可直接返回泛型构造表达式、同类型参数、已定型的局部变量或另一匹配的调用结果。复杂控制流若无法证明所有分支均已返回，需要在末尾显式返回。
- 普通 Std 容器在传参和返回时按值传递 Box，共享底层 C++ 容器。函数内修改元素对调用者可见。返回传入的容器后，通过返回值修改元素也会影响原容器，详见[双向修改示例](TYPE_ANNOTATIONS.md#传参和返回)。可在分支和循环中用独立赋值接收返回值，也可以让该局部变量重新绑定到同类型返回值。
- `std::list` 和 `std::dict` 在按值传参和返回时保留 PHP 数组的写时复制。上例中 `append_id()` 显式使用 `&`，因此追加操作会修改调用者的数组。
- 含 Native Object 的 [Native Container](GLOSSARY.md) 可由局部变量、Native Class 的实例属性或静态属性持有。实例属性由所属对象追踪。按值返回时，调用方为结果容器登记独立的 GC 根。
- 声明泛型返回值或强类型回调参数的函数与方法仅供 TypePHP 静态解析的调用使用。生成器、匿名函数和箭头函数不能在自己的参数或返回位置声明泛型。普通闭包仍可作为 `std::func` 的实现。

## 强类型回调

```php
function measure(std::func<(string): int> $fn, string $text): int
{
    return $fn($text);
}

function check(std::func<(int, string): bool> $fn): bool
{
    return $fn(3, 'abc');
}

function finish(std::func<(): void> $fn): void
{
    $fn();
}

function main(): void
{
    var_dump(measure(fn(string $s): int => strlen($s), 'abc'));
    finish(function (): void { echo "done\n"; });
}
```

签名按顺序列出参数类型，之后写返回类型。支持 `int`、`float`、`bool`、`string`、`array`、`object`、具体类名和 `mixed`，返回类型另可用 `void`。

可以传入匿名函数、箭头函数或已有的同签名函数值。参数按位置传递。编译器检查参数数量、类型和引用标记。例如 `std::func<(int &, string): void>` 的第一个参数按引用传递。

```php
function makeLength(): std::func<(string): int>
{
    return fn($s) => strlen($s);
}

function main(): void
{
    $length = makeLength();
    $callbacks = ['length' => $length];
    $read = $callbacks['length']->toStdFunc<(string): int>();
    echo $read('abc'); // 3
}
```

只有签名不含 Native Class 的回调才能放进 PHP 数组。从数组取出的值已失去静态签名。用 `toStdFunc` 恢复时，类型不符会抛出 `TypeError`。类型推断、引用、赋值和运行时匹配详见[强类型函数与闭包](STD_FUNC_DESIGN.md)。

也可以在 Zend Class 或 Native Class 中声明 `public std::func<(string): int> $callback;`，再把对象存入 Map。读出属性后仍保留签名。回调参数和返回类型不能再写泛型。

## 语法边界

| 位置 | 允许的形式 | 不允许的形式 |
| --- | --- | --- |
| 容器构造 | 零个或一个位置实参 | 命名实参、参数展开、多个初始化值 |
| 类型恢复 | `$value->toStdVector<int>()` 等七种关键词方法 | 非空实参列表、静态调用、`?->` |
| 回调 | 用 `std::func` 声明签名，用闭包提供实现 | `std::func<(): int>()` 构造、引用返回、泛型参数或结果 |
| 类型组合 | 通过类属性组织容器和回调，通过维度列表表达多维定长数组 | 嵌套泛型、用户定义的泛型类或函数 |

## 区分泛型与比较运算

```php
f(std::map<int, string>($data)); // 一个参数，创建 Map
f(std::map < A, B > ($x));       // 两个参数，分别比较大小
f((std::map < A), (B > $x));     // 用括号明确两个比较表达式
```

当同一段代码可以有两种解释时，紧贴 `<`、符合内置类型参数结构和调用位置的写法优先按泛型解析。例如 `f(std::map<A,B>($x))` 会解析为一个参数，随后由编译器检查键和值的类型。若要比较类常量，建议给比较表达式加括号。

用户定义的类、函数和方法不支持泛型。普通 PHP 运算符 `<=`、`>=`、`<=>`、`<<` 和 `>>` 保持原有含义。
