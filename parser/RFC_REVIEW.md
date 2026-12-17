# TypePHP 扩展语法审查稿

讨论依据为 `../rfc/async.md` 和 `../rfc/generic.md`。异步部分的初版接口和边界行为参见[异步程序](../docs/zh-cn/ASYNC.md)。[Std 泛型初版](../docs/zh-cn/GENERICS.md)已实现，以下保留设计与后续扩展边界。

## 1. 异步调用与等待

### 已确认的接口

TypePHP 负责定义语义，第一版由 Swoole 提供调度、通道和同步能力。驱动可替换。应用代码只依赖 TypePHP 的接口。通道、倒计数同步器和套接字沿用 `std::` 静态调用语法，不新增全局函数或关键字。

| 接口 | 约定 |
| --- | --- |
| `std::chan($capacity)` | 创建通道。使用 `push($data)` 和 `pull()`，两个操作都可附加超时时间 |
| `std::latch($count)` | 创建初始计数为 `$count` 的倒计数同步器，按键保存结果 |
| `$latch->done($key, $value)` | 先按键保存结果，再将计数减一。计数归零时唤醒等待方 |
| `$latch->wait()` | 等待计数归零，直接返回结果数组 |
| `std::socket($domain, $type, $protocol = 0)` | 创建协程套接字，接受的连接使用相同封装 |
| `$result = async call()` | 同步赋值，接收变量必须为 `var`，初始值是 Promise 对象 |
| `await $result` | 等待任务完成并用返回值原地替换变量。多个变量可用逗号分隔 |

任务必须自行捕获异常。任何未捕获的 `Throwable` 逃出任务入口都将导致当前进程立即退出，无论任务是否有等待者。运行时应在任务边界处理这种情况。任务对象无需保存异常，`await` 和 `wait()` 均不向外层抛出子任务异常。服务进程内的其他协程也会随进程终止。

```php
$latch = std::latch(count($urls));
foreach ($urls as $key => $url) {
    async (function ($url) use ($latch, $key) {
        try {
            $value = fetch_url($url);
        } catch (\Throwable $e) {
            $value = -1;
        }
        $latch->done($key, $value);
    })($url);
}
$results = $latch->wait();
```

已处理的失败也要投递一次结果。捕获后直接返回会造成计数不足。初版按秒设置通道超时，超时抛出 `TypePhp\Async\TimeoutException`。倒计数同步器按投递顺序保存结果，重复键和超额投递抛出 `LogicException`。

### 已确认的 Promise 语义

```php
$a = async fetch_url($url);
$b = $a;
await $a;
var_dump($b->isCompleted()); // true
await $b;
```

`async` 修饰调用，`await` 是语句。接收变量始终使用 `php::Var` 存储。即使任务在启动时已完成，变量仍持有 Promise，调用方可用 `isCompleted()` 查询状态。只有执行 `await` 才会将指定变量替换为实际返回值。

Promise 是 Zend Object。普通赋值共享同一个 Promise，任务只执行一次。上例中等待 `$a` 后，`$b` 仍可独立取得已保存的结果。任务运行期间独立持有 Promise 的引用，完成时只更新 Promise 并唤醒等待者，不保存或写入调用方局部变量的地址。

### 实现注意事项

- 本机 Swoole 6.3.2-dev 的子协程可以在创建调用返回前执行到第一次挂起。用户函数抛出异常时，即使尚未挂起，也适用任务边界规则。接收者、动态方法名和参数建议在调用方依次求值一次。调用方求值失败、驱动启动失败与任务执行失败需要分别定义。
- `async` 提供协作式并发。阻塞 I/O 需要相应的协程支持或 Hook。初版仅支持 `bin` 的 Embed 入口。启动时启用 Swoole Hook，在协程中运行 `main()`，并统一调用一次 `Event::wait()`。
- 引用参数、闭包引用捕获、Native Object 和 Native Container 要验证挂起期间的所有权与 GC 根。原生指针不能经 Zend 回调参数传递。

## 2. Std 泛型

类型位置写 `std::名称<类型实参>`，创建值时追加 `(...)`。六种容器统一使用显式类型实参。首版覆盖下列场景，暂不开放用户自定义泛型。

| 阶段 | 语法与约束 |
| --- | --- |
| 创建 | 覆盖 `array`、`vector`、`map`、`orderedMap`、`list` 和 `dict`。`std::vector<int>(1024)` 的初始长度为 1024。`std::map<string, int>([])` 可创建空映射。非空初始化按声明逐项检查键和值 |
| 参数和属性 | `std::map<int, User>` 直接声明完整的键值类型，类名按命名空间和别名解析 |
| 返回值 | `bar(): std::vector<string>` 要求函数所有正常出口都返回匹配容器。调用端必须恢复类型并保持所有权。普通 Std 容器可复用 Box。返回 Native Container 还涉及存储和 GC 根转移，不能返回局部容器的引用 |
| 回调 | `std::func<(): void>`、`std::func<(string): int>`、`std::func<(int, string): bool>` 依次列出参数类型和返回类型。首版要求可静态验证的固定签名。参数类型后加 `&` 表示引用。引用返回值、可变参数和动态回调暂缓，参见 [强类型函数与闭包](../docs/zh-cn/STD_FUNC_DESIGN.md) |

### 定长数组与强类型 PHP 数组

`std::array<int, [3, 4]>` 表示 3 行 4 列。维度按外到内排列，`$matrix[2][3]` 是最后一个元素。保留 `dimensions = [3, 4]`，生成代码使用的 `sizes = [4, 3]` 只在内部转换一次。回归测试需验证按完整维度传参，并拒绝形状为 `[4, 3]` 或 `[12]` 的值。

`std::array<int, 16>` 与 `std::array<int, [16]>` 等价。只接受非负整数字面量或非空维度列表，检查总元素数和字节数是否溢出。只有定长数组允许多维结构，统一用维度列表表达。禁止将泛型容器作为另一容器的类型实参。

`std::list<int>` 和 `std::dict<string, int>` 支持从已有值转换，与 `toStdList<T>()` 和 `toStdDict<K, V>()` 共享检查逻辑。沿用[强类型 PHP 数组](../docs/zh-cn/TYPED_ARRAYS.md)的 Zend Array 存储、写时复制、键约束和引用规则。

## 3. 解析与工具链

`std::chan()`、`std::latch()` 和 `std::socket()` 解析为 `Expr\StaticCall`。即使源文件没有 `async` 或 `await`，使用任一工厂也会引入异步运行时和 Swoole 依赖。

泛型识别限定在 TypePHP 方言的 Std 类型和工厂位置。PHP 8.4 和 8.5 将 `std::array` 和 `std::list` 的成员名分别标记为 `T_ARRAY` 和 `T_LIST`。两者还会将 `std::func<(string): int>` 中的 `(string)` 合成 `T_STRING_CAST`。只在签名的参数列表位置按单参数类型解析这类 token，保留原始行号和字节位置。

泛型名与 `<` 必须相邻。词法器只为 `std` 或 `\std` 的六种内置容器和 `func` 及其对应的七个转换方法检查类型参数结构及使用位置。空格、换行和注释均可阻止识别。转换方法还要求 `>` 后跟空参数列表。例如 `$box->toStdMap<string, int>()` 是容器转换，`f($obj->toStdMap<A, B> ($x))` 仍然是两个比较表达式。

- `f(std::map<A,B>($x))` 优先按一个泛型实参解析。`f(std::map < A, B > ($x))` 保留两个比较实参。
- `function f(std::map<A,B> $x)` 声明一个参数。`f(std::map<A,B> $x)` 保留两个比较实参。属性、参数和返回类型需要各自匹配声明位置。
- `std::func` 不能构造，`$ok ? std::func<(A) : B > ($x)` 中的冒号属于三元表达式。新增泛型产生式时须同步检查词法前瞻和 `GenericSyntaxTest` 中的上游 AST 对照用例。

`async()`、`await()`、`$obj->async()` 和普通 PHP 的比较、移位及类型转换需要保持原有解析。特别是 `async (function () {})();` 也能被 PHP 解释为调用名为 async 的函数后再调用返回值。需要为这类二义性制定明确规则。

TypePHP 方言只进入 AOT 源码解析。ZendVM 执行的 PHP、直接交给 OPcache 的 embedded files、对外 PHP stub 及第三方工具要保留 PHP 语法。库 stub 使用内部元数据保存签名，生成 Zend arginfo 时过滤这些元数据。

泛型语法、AST 节点和词法适配沿用现有方言扩展机制，保留 `parser/upstream/` 的原始镜像。声明缓存和库元数据需保留完整类型与维度。
