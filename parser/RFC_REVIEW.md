# TypePHP 扩展语法审查稿

讨论依据为 `../rfc/async.md` 和 `../rfc/generic.md`。异步部分的初版接口和边界行为参见[异步程序](../docs/zh-cn/ASYNC.md)。泛型仍在讨论中。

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

| 位置 | 建议 |
| --- | --- |
| 参数和属性 | `std::map<int, User>` 复用 `#[StdMap(Type::Int, User::class)]` 的完整类型校验和存储规则。重复声明注解与泛型时给出诊断 |
| 创建 | `std::map<string, int>([])` 已给定类型，可以创建空容器。非空初始化逐项检查键和值，保留用户声明的类型，特别是父类或接口元素 |
| 定长数组 | 建议用 `std::array<T, N>`。例如 `std::array<std::array<int, 3>, 2>` 对应维度 `[2, 3]`。仅允许 array 嵌套 array。vector、map、orderedMap 均禁止嵌套泛型容器 |
| 返回值 | `bar(): std::vector<string>` 要求函数所有正常出口都返回匹配容器。调用端必须恢复类型并保持所有权。普通 Std 容器可复用 Box。返回 Native Container 还涉及存储和 GC 根转移，不能返回局部容器的引用 |
| 回调 | `std::func<int(string)>` 描述参数和返回值签名。建议单独讨论可调用对象、签名检查、引用、可变参数和动态回调，参见 [StdFunc 历史方案](../docs/zh-cn/STD_FUNC_DESIGN.md) |

## 3. 解析与工具链

`std::chan()`、`std::latch()` 和 `std::socket()` 解析为 `Expr\StaticCall`。即使源文件没有 `async` 或 `await`，使用任一工厂也会引入异步运行时和 Swoole 依赖。

PHP tokenizer 会将 `int(string)` 的 `(string)` 合成 `T_STRING_CAST`。建议保留原稿写法，只在泛型签名的词法上下文中拆分该 token，并保留行号和字节位置。

`async()`、`await()`、`$obj->async()` 和普通 PHP 的比较、移位及类型转换需要保持原有解析。特别是 `async (function () {})();` 也能被 PHP 解释为调用名为 async 的函数后再调用返回值。需要为这类二义性制定明确规则。

TypePHP 方言只进入 AOT 源码解析。ZendVM 执行的 PHP、直接交给 OPcache 的 embedded files、对外 PHP stub 及第三方工具要保留 PHP 语法。库导出还需决定如何保存泛型元数据，以及如何处理仅 AOT 可用的签名。

定长数组可比较两种表示。嵌套写法 `std::array<std::array<int, 3>, 2>` 直接表达元素类型，按维度顺序书写的 `std::array<int, 2, 3>` 更接近已有的 `#[StdArray(Type::Int, [2, 3])]`。两者都能复用相同的类型信息。最终语法待讨论。
