# Swoole AOT 强类型高性能容器，数组访问性能提升 10 倍

本文介绍四种 C++ 容器的[泛型声明](TYPE_ANNOTATIONS.md)和操作。保留 Zend Array 存储的 list 和 dict 见[强类型 PHP 数组](TYPED_ARRAYS.md)。

> [术语表](GLOSSARY.md)中的 Native Container（原生容器）专指保存 [Native Object](NATIVE_CLASS_OBJECT.md) 的 Std 容器。
> 它直接使用 C++ 存储，支持强类型引用参数和 Native Class 的实例、静态属性。普通 Std 容器局部变量通常使用 PHPX Box。
> 详见[对象存储与传递模型](OBJECT_STORAGE_AND_PASSING_MODELS.md)。

Swoole AOT 编译器为 PHP 提供了一组 `std` 强类型容器，用于在 AOT 编译场景下替代部分性能敏感路径中的 PHP Array。它们保留接近 PHP 的访问语法，同时让编译器获得明确的元素类型、键类型和容器结构，从而生成更直接、更低开销的 C++ 代码。

## PHP Array 的问题

PHP Array 是一个非常灵活的数据结构，它既可以作为列表，也可以作为哈希表、字典、结构体使用：

```php
$data = [];
$data[] = 1;
$data["name"] = "swoole";
$data[10] = new stdClass();
```

这种灵活性带来了便利，但在大型工程和高性能场景中也会产生问题。

### 编程规范问题

PHP Array 的 key 和 value 类型都不固定，容易出现隐式约定：

```php
$user = [
    "id" => 1,
    "name" => "alice",
    "tags" => ["php", "swoole"],
];
```

这类结构通常依赖注释、文档或团队规范来保证正确性：

```php
/**
 * @param array{id:int, name:string, tags:string[]} $user
 */
function saveUser(array $user): void
{
}
```

但运行时并不会天然保证：

- `id` 一定是 int
- `name` 一定存在
- `tags` 一定是字符串数组
- 数组是否连续
- key 是 int 还是 string
- value 是否混入了其他类型

这会导致大量防御式代码：

```php
if (!isset($user["id"]) || !is_int($user["id"])) {
    throw new InvalidArgumentException("invalid user id");
}
```

在 AOT 编译场景中，类型不确定也会限制编译器优化。编译器无法可靠推断数组内部元素类型，就只能保守生成通用的 `php::Array` / `php::Var` 操作。

### 性能问题

PHP Array 是通用 HashTable，适合动态语言语义，但不是所有场景的最优数据结构。

典型开销包括：

- 每个元素都需要保存 zval 类型信息
- key/value 都是动态结构
- int key 和 string key 混用需要兼容处理
- 元素访问通常需要哈希查找或间接访问
- 内存布局不连续，CPU cache 命中率较低
- value 类型不确定，计算前可能需要动态类型转换
- copy-on-write、引用计数等机制带来额外运行时成本

例如：

```php
$sum = 0;
foreach ($numbers as $n) {
    $sum += $n;
}
```

如果 `$numbers` 是普通 PHP Array，编译器无法确认每个元素一定是 int。即使业务上知道它是 `int[]`，底层仍需要保留动态类型处理能力。

## std 强类型容器

Swoole AOT 提供 `std` 容器，用来表达“这个容器的结构和元素类型在编译期就是确定的”。

目前支持：

- `std::array`
- `std::vector`
- `std::orderedMap`
- `std::map`

它们的目标不是完全替代 PHP Array，而是用于性能敏感、结构稳定、类型明确的代码路径。

### 如何清空容器

```php
$scores = std::vector<int>([80, 95]);
$scores->clear();
$scores[] = 100;
echo $scores[0];  // 100
```

Vector、Map 和 OrderedMap 清空后长度为 0。共享容器的其他变量也会看到这个变化。定长 Array 保留各维长度，元素重置为初始值。遍历可变长容器时不能清空它。

编译器禁止 `unset($scores)` 和用动态值覆盖容器变量。在 Vector 或 Array 中，`unset($scores[0])` 只重置该元素，长度不变。

### 可以直接读取函数返回的容器吗？

如果 `items()` 返回 `std::vector<int>`，可以直接写 `items()[0]`、`count(items())` 或 `foreach (items() as $item)`。每处调用只执行一次。需要多次读写同一份数据时，先写 `$items = items();`。

## std::array

`std::array` 是固定长度数组，长度和元素类型在编译期确定。

```php
function main(): void
{
    $array = std::array<int, 100>();

    $array[0] = 123;
    $array[99] = 456;

    var_dump($array[0]);
}
```

特点：

- 固定长度
- 支持边界检查
- 元素类型固定
- 支持嵌套结构
- 适合矩阵、定长缓冲区、固定结构数据

嵌套示例：

```php
function main(): void
{
    $matrix = std::array<int, [3, 4]>();

    $matrix[0][0] = 10;
    $matrix[2][3] = 99;

    var_dump($matrix[2][3]);
}
```

`std::array` 支持同类型 copy：

```php
function main(): void
{
    $a = std::array<int, 3>();
    $b = std::array<int, [2, 3]>();

    $b[1][0] = 10;
    $b[1][1] = 20;
    $b[1][2] = 30;

    $a = $b[1]; // 允许，类型完全一致，执行 std::array copy
}
```

## std::vector

`std::vector` 是动态长度连续数组。

```php
function main(): void
{
    $vector = std::vector<int>();

    $vector[] = 1;
    $vector[] = 2;
    $vector[] = 3;

    var_dump($vector[1]);
    var_dump(count($vector));
}
```

也可以指定初始长度：

```php
$vector = std::vector<float>(1024);
```

特点：

- 动态长度
- 连续内存
- 适合大量同类型元素
- 访问性能优于 PHP Array
- 元素类型固定

同类型 vector 可以 copy：

```php
$a = std::vector<int>();
$b = std::vector<int>();

$b[] = 10;
$b[] = 20;

$a = $b; // 允许，类型完全一致，执行容器 copy
```

### foreach 中修改元素

遍历 `std::vector`、`std::map` 或 `std::orderedMap` 时，可以更新已经存在的元素值，例如使用 `+=`：

```php
foreach ($vector as $index => $value) {
    $vector[$index] += 10;
}
```

遍历期间不能执行可能使 C++ iterator 失效的结构修改，包括追加元素、插入或覆盖 key、`unset()` 以及整体替换容器。编译器会直接报告错误。需要改变结构时，先记录待处理的 key，结束 `foreach` 后再统一修改。

## std::orderedMap

`std::orderedMap` 是有序 key-value 容器。

```php
function main(): void
{
    $map = std::orderedMap<string, int>();

    $map["a"] = 1;
    $map["b"] = 2;

    var_dump($map["a"]);
}
```

特点：

- key 类型固定
- value 类型固定
- 适合需要稳定 key-value 结构的场景
- 支持 string key 和 int key

示例：

```php
$map = std::orderedMap<int, float>();

$map[10] = 1.25;
$map[20] = 3.5;
```

同类型 orderedMap 容器可以 copy：

```php
$a = std::orderedMap<int, int>();
$b = std::orderedMap<int, int>();

$b[10] = 100;
$a = $b;
```

## std::map

`std::map` 是哈希表 key-value 容器。

```php
function main(): void
{
    $map = std::map<int, int>();

    $map[100] = 1;
    $map[200] = 2;

    var_dump($map[100]);
}
```

特点：

- key 类型固定
- value 类型固定
- 适合大量 key-value 查找
- 通常用于不要求顺序的映射场景

同类型 map 可以 copy：

```php
$a = std::map<int, int>();
$b = std::map<int, int>();

$b[1] = 42;
$a = $b;
```

## 支持的元素类型

内置元素类型包括 `int`、`float`、`bool`、`string`、`array`、`object`、`any`、`stream`、`box`、`bigint`、`bigfloat` 和 `decimal`。

也可以使用类名作为 value 类型：

```php
class User
{
}

$vector = std::vector<User>();
$array = std::array<User, 10>();
$map = std::orderedMap<string, User>();
```

类类型容器会在写入时检查对象类型，避免错误对象混入。

## 与 PHP Array 的转换

当 std 容器赋值给普通变量时，会自动转换为 PHP Array：

```php
function main(): void
{
    $vector = std::vector<int>();
    $vector[] = 1;
    $vector[] = 2;

    $array = $vector; // 转为 PHP Array

    var_dump(is_array($array)); // true
}
```

如果左值本身是同类型 std 容器，则执行容器 copy，而不是转 PHP Array：

```php
$a = std::vector<int>();
$b = std::vector<int>();

$a = $b; // std::vector copy
```

如果类型不同，则不允许 copy：

```php
$a = std::vector<int>();
$b = std::vector<float>();

$a = $b; // 编译失败
```

## 参数和返回值

使用完整的泛型类型声明参数和返回值。普通 Std 容器**按值传递 Box，共享底层 C++ 容器**。函数修改元素时，调用者可以看到修改。函数返回传入的容器时，原变量和接收返回值的变量仍共享内容，详见[双向修改示例](TYPE_ANNOTATIONS.md#传参和返回)。

继承的可读写属性必须保留完整泛型类型。例如，父类的 `std::list<int>` 属性不能在子类中改成 `std::list<string>`。TypePHP 还禁止子类声明与父类私有属性同名的属性。

下面的 `values()` 创建一个新容器。调用方持有返回的 Box，随后调用 `update()` 修改同一个容器。

```php
function update(std::vector<int> $vector): void
{
    $vector[0] = 100;
}

function values(): std::vector<int>
{
    return std::vector<int>([1, 2]);
}

function main(): void
{
    $vector = values();
    update($vector);
    var_dump($vector[0]); // int(100)
}
```

从已有 Box 恢复变量时可写 `$vector = $boxes['items']->toStdVector<int>();`。已知的容器类型不匹配会在编译期报错。动态 Box 的实际类型不匹配时抛出 `TypeError`。保存 Native Object 的容器通过 C++ 引用传递，不能通过 Box 恢复或按值返回。详见[存储与传递规则](TYPE_ANNOTATIONS.md)。

从 PHP 数组或已有 Box 创建独立容器时使用泛型构造表达式。`std::vector<int>($data)` 要求 PHP 数组满足 `array_is_list()`。`std::vector<int>($box)` 校验类型后复制向量。四种容器的规则见[运行时初始化](STD_CONTAINER_INITIALIZATION.md)。

## 编译原理简介

普通 PHP Array 在 AOT 编译时通常会被表示为动态结构：

```cpp
php::Array
php::Var
```

这意味着每次访问都需要保留 PHP 动态语义。

std 容器则不同。编译器在解析代码时记录容器元信息：

- 容器类型
- 元素类型
- key 类型
- class 类型
- `std::array` 的维度信息
- 类型 ID

例如：

```php
$vector = std::vector<int>();
```

可以生成类似：

```cpp
php::StdVector<php::Int> vector;
```

再例如：

```php
$array = std::array<int, [2, 3]>();
```

可以生成类似：

```cpp
php::StdArray<php::StdArray<php::Int, 3>, 2> array;
```

因此编译器可以直接生成强类型访问代码：

```php
$array[1][2] = 100;
```

对应接近：

```cpp
array[safeIndex(1, 2)][safeIndex(2, 3)] = 100;
```

这带来几个收益：

- 类型转换在编译期确定
- 容器访问路径更短
- 元素布局更紧凑
- C++ 编译器可以进一步优化
- 错误更早暴露在编译期
- 对性能敏感代码更友好

## 使用建议

适合使用 std 容器的场景：

- 大量数值计算
- 固定结构数据
- 大量同类型元素
- 高频循环中的数组访问
- key/value 类型稳定的映射表
- 需要减少 PHP Array 动态开销的热点路径

不适合使用 std 容器的场景：

- 数据结构高度动态
- key/value 类型经常变化
- 需要完全兼容 PHP Array 行为
- 业务层灵活对象结构
- 数据来自外部输入且结构不稳定

推荐方式是：业务边界仍使用 PHP Array 或对象，性能热点内部使用 std 容器。

## 性能测试
### PHP 数组
测试代码：
```php
$u = (int)$argv[1];
echo "u: $u\n";
$r = rand(0, 10000);
$a = array_fill(0, 10000, 0);

$begin = microtime(true);
for ($i = 0; $i < 10000; $i++) {
    for ($j = 0; $j < 100000; $j++) {
        $a[$i] += $j % $u;
    }
    $a[$i] += $r;
}

echo $a[$r] . "\n";
$end = microtime(true);
echo "sec: " . ($end - $begin) . "\n";
```
测试结果：
```bash
php examples/array-loop/jit.php 999999
u: 999999
4999953010
sec: 67.638107061386108
```

### std::array
测试代码：
```php
function main(int $argc, array $argv): void
{
    $u = (int)$argv[2];
    echo "u: $u\n";
    $r = rand(0, 10000);
    $a = std::array<int, 10000>();

    $begin = microtime(true);
    for ($i = 0; $i < 10000; $i++) {
        for ($j = 0; $j < 100000; $j++) {
            $a[$i] += $j % $u;
        }
        $a[$i] += $r;
    }

    echo $a[$r] . "\n";
    $end = microtime(true);
    echo "sec: " . ($end - $begin) . "\n";
}
```

测试结果：
```shell
./main examples/array-loop/main.php 999999
u: 999999
4999950397
sec: 6.3918659687042236
```

### C++ 测试
测试代码：
```cpp
#include <iostream>
#include <vector>
#include <cstdlib>
#include <ctime>
#include <chrono>

int main(int argc, char* argv[]) {
    std::srand(static_cast<unsigned>(std::time(nullptr)));

    long u = std::stoi(argv[1]);
    std::cout << "u: " << u << "\n";

    long r = std::rand() % 10001;
    std::vector<long> a(10000, 0);

    auto begin = std::chrono::high_resolution_clock::now();

    for (int i = 0; i < 10000; i++) {
        for (int j = 0; j < 100000; j++) {
            a[i] += j % u;
        }
        a[i] += r;
    }

    std::cout << a[r] << "\n";

    auto end = std::chrono::high_resolution_clock::now();
    std::chrono::duration<double> diff = end - begin;
    std::cout << "sec: " << diff.count() << "\n";

    return 0;
}
```
测试结果
```bash
g++ examples/array-loop/loop.cc -o loop -O3
./loop 999999
u: 999999
4999954742
sec: 6.22351
swoole@swoole-26:~/workspace/aot/compiler$ 
```

### 结论
`AOT`编译器提供的`std::array`容器性几乎是`PHP Array`的`10`倍，与`C++`的`std::vector`性能是完全一致的。

## 总结

PHP Array 是通用、灵活、表达力强的数据结构，但它的动态性会带来类型规范和性能上的成本。

Swoole AOT 的 std 容器提供了一条更适合编译优化的路径：

- 用 `std::array` 表达固定长度强类型数组
- 用 `std::vector` 表达动态连续强类型数组
- 用 `std::orderedMap` / `std::map` 表达强类型映射
- 普通变量接收 std 容器时自动转 PHP Array
- 同类型 std 容器之间支持原生 copy
- 泛型参数在函数间传递容器引用

它们让 PHP 代码在保持较高可读性的同时，为 AOT 编译器提供足够明确的类型信息，从而获得更稳定、更可预测的性能表现。
