# Std 泛型

TypePHP AOT 源文件支持内置容器和回调签名的泛型写法。直接交给 ZendVM 或 OPcache 的 PHP 文件继续使用 PHP 语法。六种容器统一使用显式泛型。初始化列表中的元素用于检查类型，不能省略类型实参。

泛型名称必须紧贴左尖括号 `<`。写成 `std::map<string, int>`，名称与 `<` 之间不能有空格、换行或注释。尖括号内可以留空格。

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

泛型不能嵌套。多维数组使用维度列表，例如 `std::array<int, [3, 4]>`。六种标准容器都不支持将 `std::func` 作为元素类型。例如，`std::map<int, std::func<(string): int>>` 无法编译。可以用 `std::map<int, Closure>` 保存闭包，取出后用 `toStdFunc` 检查并恢复签名。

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

向量和定长数组只接受满足 `array_is_list()` 的 PHP 数组，定长数组还会逐层检查长度。映射按实际键类型逐项检查，list 只能用于整数键映射。元素类型错误抛出 `TypeError`，list 结构或长度不符抛出 `ValueError`。

从已有 Box 构造时，`std::vector<int>($box)` 校验类型并复制内容。需要修改原容器时用 `$box->toStdVector<int>()`。详见[运行时初始化](STD_CONTAINER_INITIALIZATION.md)。

## 维度与存储

`array` 的维度从外到内排列。上例有 3 行 4 列。`[4, 3]` 和 `[12]` 均不匹配。单维的 `16` 和 `[16]` 等价。长度限非负整数字面量，维度列表不能为空，显式初始化必须匹配每一层长度。多维容器统一用维度列表表达，不允许嵌套泛型类型实参。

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

- 参数和属性直接使用泛型类型，无需另写 `array` 或 `box`。属性读写和 Native Class 静态属性的清理沿用现有规则。
- 具名函数和方法的各条正常路径必须显式返回匹配类型。可直接返回泛型构造表达式、同类型参数、已定型的局部变量或另一匹配的调用结果。复杂控制流若无法证明所有分支均已返回，需要在末尾显式返回。
- 普通 Std 容器在传参和返回时按值传递 Box，共享底层 C++ 容器。函数内修改元素对调用者可见。返回传入的容器后，通过返回值修改元素也会影响原容器，详见[双向修改示例](TYPE_ANNOTATIONS.md#传参和返回)。接收返回值时，在函数顶层用一条独立赋值声明新局部变量。
- `std::list` 和 `std::dict` 在按值传参和返回时保留 PHP 数组的写时复制。上例中 `append_id()` 显式使用 `&`，因此追加操作会修改调用者的数组。
- 含 Native Object 的 [Native Container](GLOSSARY.md) 可由局部变量、Native Class 的实例属性或静态属性持有。实例属性由所属对象追踪。可以按现有规则传参，首版禁止通过返回值转移 GC 根。
- 声明泛型返回值或下述回调参数的函数与方法仅供 TypePHP 静态解析的调用使用。首版不支持生成器、匿名函数的泛型声明或自定义泛型。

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

签名按顺序列出参数类型，之后写返回类型。支持 `int`、`float`、`bool`、`string`、`array`、`object` 和 `mixed`，返回类型另可用 `void`。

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

从 PHP 数组取出的值已失去静态签名。用 `toStdFunc` 恢复时，类型不符会抛出 `TypeError`。类型推断、引用、赋值和运行时匹配详见[强类型函数与闭包](STD_FUNC_DESIGN.md)。

也可以在 Zend Class 或 Native Class 中声明 `public std::func<(string): int> $callback;`，再把对象存入 Map。读出属性后仍保留签名。回调参数和返回类型不能再写泛型。

## 区分泛型与比较运算

```php
f(std::map<int, string>($data)); // 一个参数，创建 Map
f(std::map < A, B > ($x));       // 两个参数，分别比较大小
f((std::map < A), (B > $x));     // 用括号明确两个比较表达式
```

当同一段代码可以有两种解释时，紧贴 `<`、符合内置类型参数结构和调用位置的写法优先按泛型解析。例如 `f(std::map<A,B>($x))` 会解析为一个参数，随后由编译器检查键和值的类型。若要比较类常量，建议给比较表达式加括号。

用户定义的类、函数和方法不支持泛型。普通 PHP 运算符 `<=`、`>=`、`<=>`、`<<` 和 `>>` 保持原有含义。
