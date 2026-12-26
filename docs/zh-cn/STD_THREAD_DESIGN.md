# std::thread 多线程设计

**状态：设计已批准。** 首版目标为 Linux、macOS 和 Windows。三平台的 ZTS CI 都必须使用自举编译器运行 [线程 PHPT](../../tests/compiler/thread)，缺少用例、跳过或执行失败均不能通过。第 9 节是验收计划，实际结果以各平台 CI 记录为准。

## 1. 设计结论

一次 `std::thread()` 调用启动一个 Swoole 工作线程，在独立的 PHP 请求中执行一次编译后的闭包。tpc 负责生成具名入口、检查传递边界、注册类型别名。Swoole 负责创建线程、传输数据、同步、回收和保存结果。无需部署 worker 脚本。

| 已确认的约定 | 对程序的影响 |
| --- | --- |
| `std::thread()` 是编译期函数 | 第一个实参的表达式必须直接是 `Expr\Closure` 或 `Expr\ArrowFunction`，即使能追溯到闭包定义也不接受变量 |
| 非静态入口按需隐式捕获 `$this` | 工作线程使用反序列化得到的独立对象，修改不会写回原实例 |
| 允许 `static function` 和 `static fn` | 禁止捕获外层 `$this`，违反时编译报错。其他变量的按值捕获规则不变 |
| 首版为 tpc AOT 的 `bin`（Embed），PHP ZTS，Swoole 6.3 线程支持 | 保留 ext 的设计，首版不开放 |
| `Std\Thread` 和 `Std\Thread\*` 是类型别名 | 保持 Swoole 的对象身份、方法、常量、返回值和错误行为 |
| 普通数据按值复制，支持所有符合 PHP 序列化协议的对象 | 不要求 DTO 标记。禁止跨线程引用及写回，单份副本内部保留 PHP 序列化能表达的关系 |
| Swoole 的线程安全资源是显式共享的例外 | 顶层位置实参和按值捕获均可传入。线程各持本请求的对象，共享底层资源 |
| std 泛型容器是否跨线程传递仍待定 | 不承诺自动转换、复制或共享。见第 8 节 |

**编译期硬性规则**：任何线程入口的 `use (&$value)` 都必须报错。即使变量未使用、只读、类型为 `mixed` 或持有线程安全的 Queue，也不能自动改成按值捕获，不能延迟到运行时。

首版边界汇总见第 10 节。

## 2. 从调用方看

~~~php
function main(): void
{
    $prefix = 'job-';
    $done = new Std\Thread\Atomic(0);
    $queue = new Std\Thread\Queue();
    $args = [20, 22];

    $thread = std::thread(
        function (Std\Thread\Queue $out, int $id, int ...$numbers) use ($prefix, $done): int {
            $out->push($prefix . $id, Std\Thread\Queue::NOTIFY_ONE);
            $done->add();
            return array_sum($numbers);
        },
        $queue, 7, ...$args
    );

    if (!$thread->join() || $thread->getExitStatus() !== 0) {
        throw new RuntimeException('worker failed');
    }
    var_dump($thread->getResult(), $done->get(), $queue->pop(1.0));
    // int(42), int(1), string(5) "job-7"
}
~~~

无捕获、无形参也可以启动。闭包声明的形参直接接收展开后的实参。保留 PHP 用户函数接收额外位置实参的能力，支持题述的零形参写法。

~~~php
$thread = std::thread(function () {
    // 在工作线程中执行
}, $arg1, $arg2, ...$args);
$thread->join();
~~~

### 2.1 工厂和类型别名

`std::thread(闭包字面量, ...位置实参): Std\Thread` 按 [TypePHP 编译期函数](COMPILE_TIME_FUNCTIONS.md) 处理。tpc 在编译期检查入口并生成具名函数。程序运行到调用点时才读取捕获、求值实参并创建线程。返回值直接是 Swoole 对象。支持赋值、返回、传参及方法链。使用对象别名赋值后，两处操作同一个线程，不能各自成功 join 一次。

在项目模块初始化时，将下列全限定名注册为对应 Swoole 内部类的持久别名。表中的方法仅列常用项，签名、常量、接口和平台差异以目标扩展为准。

| TypePHP 名称 | Swoole 类 | 常用操作 |
| --- | --- | --- |
| `Std\Thread` | `Swoole\Thread` | `$id`、`join()`、`joinable()`、`isAlive()`、`detach()`、`getExitStatus()`、`getResult()` |
| `Std\Thread\Lock` | `Swoole\Thread\Lock` | `lock()`、`unlock()`，锁类型由构造参数选择 |
| `Std\Thread\Atomic` | `Swoole\Thread\Atomic` | `add()`、`sub()`、`get()`、`set()`、`cmpset()`、`wait()`、`wakeup()` |
| `Std\Thread\Atomic\Long` | `Swoole\Thread\Atomic\Long` | 加减、读写、`cmpset()`，无 `wait()`、`wakeup()` |
| `Std\Thread\Queue` | `Swoole\Thread\Queue` | `push()`、`pop()`、`count()`、`clean()` |
| `Std\Thread\Map` | `Swoole\Thread\Map` | 下标、`incr()`、`decr()`、`add()`、`update()`、`keys()`、`values()`、`toArray()` |
| `Std\Thread\ArrayList` | `Swoole\Thread\ArrayList` | 下标、追加、`incr()`、`decr()`、`count()`、`toArray()` |
| `Std\Thread\Barrier` | `Swoole\Thread\Barrier` | `new Barrier($count)` 要求至少两方，`wait()` 等待所有参与方 |

- 类型声明、类型推断、命名空间导入、`instanceof`、`new`、静态方法和类常量都应识别别名。编译器在类型比较时归一到同一类，运行时 `get_class()` 和反射可显示原名。`::class` 保留 PHP 对源码名称的解析规则。
- `Std\Thread::getId()`、`getInfo()`、`getArguments()`、`activeCount()`、`yield()` 等静态方法直接可用。目标平台缺少的能力不模拟。
- 类型别名也会公开原构造器。`new Std\Thread($entry, ...)` 等同 Swoole 的字符串入口 API。仅 `std::thread()` 执行本文的闭包转换和入参检查，不能把别名当作限制原生 API 的隔离措施。
- 相同别名已指向同一内部类可复用，指向其他类则报冲突。应在项目类链接前完成注册，所有请求看到相同映射。禁止为每个 worker 重新声明类，禁止通过继承或代理对象复制资源状态。

### 2.2 同步语义

- 一个共享操作的线程安全性由 Swoole 保证。计数用 `$map->incr('hits')` 或 `$atomic->add()`。分开读取、计算、写入可能丢失更新。多字段一致性用同一把锁保护所有参与者，成功上锁后在 `finally` 中释放。避免持锁等待另一个需要该锁的线程。
- `Queue::push($value)` 默认不唤醒等待者。配合阻塞 `pop()` 时显式用 `NOTIFY_ONE` 或 `NOTIFY_ALL`。`pop(0)` 立即返回，正数按秒限时，负数持续等待。空队列和消息 `null` 可能同值，消息协议应区分。
- `Map`、`ArrayList` 和 `Queue` 的元素转换遵循 Swoole。通过这些 API 写入的 PHP 数组可能读回为共享 Map 或 ArrayList。需要保持普通数组语义时应用可以自行编码消息。不要将共享容器的行为套到线程入口的数组实参上。
- `join()`、阻塞 `pop()`、锁等待和屏障 都可能阻塞当前 OS 线程。屏障没有超时，某个参与者创建失败或提前退出会使其他参与者永久等待。需要可恢复流程时使用有超时的消息协议。

## 3. 闭包如何成为线程入口

`std::thread()` 是编译器专门识别的线程创建语法。`ThreadValidationVisitor` 校验入口字面量，`ThreadGenerator` 将闭包体生成为独立的 `ZEND_FUNCTION`，在工作线程的新 PHP 请求中执行。参数、捕获和结果经过跨线程传值边界，入口禁止定宽签名。直接写出闭包并不保证在当前调用内执行，详见[容器内联闭包、强类型回调和线程入口](STD_FUNC_DESIGN.md#容器内联闭包强类型回调和线程入口)。

### 3.1 入口约束

**已确定的语法规则**：直接调用 `std::thread()` 时，第一个实参必须显式给出，不能由 `...` 展开提供。其原始表达式只允许 `PhpParser\Node\Expr\Closure` 或 `PhpParser\Node\Expr\ArrowFunction`。编译器在优化和常量折叠前检查节点类型，无需追踪变量来源，也不接受运行时类型为 `Closure` 的其他表达式。

~~~php
std::thread(function () {});                 // 允许
std::thread(fn(int $n) => work($n), 42);     // 允许，复用已有函数

$worker = fn() => work(42);
std::thread($worker);                        // 拒绝，即使变量只赋值一次
std::thread('work', 42);                     // 拒绝，字符串
std::thread([$obj, 'work'], 42);             // 拒绝，数组回调
std::thread(work(...), 42);                  // 拒绝，一等可调用表达式
std::thread(makeWorker());                   // 拒绝，函数调用结果
~~~

`std::func` 值和动态 callable 同样拒绝。`std::thread(...)` 本身不能作为一等可调用对象取得。展开后续线程实参的 `std::thread(fn() => work(), ...$args)` 不受入口节点限制影响。

#### 隐式捕获 `$this` 与 `static`

`static` 决定入口能否使用创建它的上下文中的 `$this`。两种入口都在独立工作线程中运行，普通数据均按值复制，线程安全资源均按 Swoole 的规则传递。

| 入口写法 | 依赖外层 `$this` | 其他变量 |
| --- | --- | --- |
| `function () { ... }` | 按需隐式捕获，工作线程使用副本 | 显式 `use ($x)` |
| `fn() => ...` | 按需隐式捕获，工作线程使用副本 | 按箭头函数规则隐式捕获 |
| `static function () { ... }` | 编译错误 | 允许 `use ($x)` |
| `static fn() => ...` | 编译错误 | 按箭头函数规则隐式捕获 |

~~~php
class Counter
{
    private int $value = 10;

    public function run(): void
    {
        $thread = std::thread(fn() => ++$this->value);
        if (!$thread->join() || $thread->getExitStatus() !== 0) {
            throw new RuntimeException('worker failed');
        }
        var_dump($thread->getResult()); // int(11)，工作线程中副本的值
        var_dump($this->value);         // int(10)，原实例保持不变
    }
}
~~~

如果只需要一个属性，可以在父线程先读取它。下面的代码均位于实例方法中。

~~~php
$step = 2;
std::thread(static fn(int $n) => $n + $step, $this->value)->join();
std::thread(static function () use ($step) { return $step; })->join();

// 以下各行是独立的编译失败用例
std::thread(static fn() => $this->value);
std::thread(static function () { return $this->value; });
std::thread(static function () { $read = fn() => $this->value; return $read(); });
~~~

- **按需捕获**。只有入口确实依赖外层实例时，才将 `$this` 加入捕获列表一次。未使用时不序列化当前实例，不触发其序列化钩子。`use ($this)` 和 `use (&$this)` 均不允许。
- **按词法作用域检查**。嵌套非静态闭包对同一外层实例的依赖向外传播。遇到静态闭包边界就拒绝该依赖。独立类的方法有自己的 `$this`，不计入外层捕获。没有可绑定实例的上下文（如静态方法）使用外层 `$this` 也在编译期报错。
- **只限制捕获**。后续实参在父线程求值，`static` 入口仍可接收 `$this->value` 或显式传入的可序列化对象。显式传入 `$this` 时，worker 通过形参访问其副本，不会获得隐式的 `$this` 绑定。
- **复制范围**。一旦需要 `$this`，按普通对象的 PHP 序列化协议传递整个实例的可序列化状态。入口读一个属性也适用。若对象含无法序列化的 Queue 等属性，可改为单独传递所需数据和共享句柄，或由类的序列化协议排除这些属性。`join()` 不合并对象状态。

静态入口诊断指向实际依赖位置，建议提示「静态线程入口不能捕获 $this，请移除 static 或通过参数传入所需数据」。

#### 捕获与调用规则

- `use (&$x)`、`function (&$x)`、`function (&...$xs)`、引用返回及边界上的 `std::ref()` 均为编译错误。限制只针对跨线程边界，worker 内部局部引用和普通调用仍按现有规则处理。
- 匿名函数使用显式 `use` 顺序，箭头函数沿用词法捕获分析，按首次出现顺序去重，排除形参、局部遮蔽和超全局。嵌套函数的参数、引用和 `yield` 归属各自作用域。拒绝入口本身为生成器。
- 保留原命名空间、导入、源文件位置、闭包魔术常量和可静态确定的声明类作用域。恢复 `$this` 后按原声明作用域检查私有和受保护成员访问，方法派发使用副本的实际类型。无法恢复的动态重绑定、晚期静态绑定或没有等价作用域的 trait 用法报错。不能因提升到全局而放宽私有访问，也不能把父请求的类指针传给 worker。
- 支持默认值、严格类型、可变参数和多个位置展开。建议首版支持 PHP 数组展开，按迭代顺序消费整数键，不按键值排序。命名参数、字符串键展开和其他展开类型在静态可知时报错，动态内容在创建前检查。有副作用的表达式只执行一次。

### 3.2 入口和参数布局

每个调用点生成一个确定名字的 Zend 内部函数。名字由项目标识、项目相对路径、源位置和必要的实例编号确定，忽略构建绝对路径和编译顺序。使用保留前缀，按 Zend 不区分大小写的查找规则检测冲突。同一调用点在循环中只注册一次，捕获值属于每次启动。

建议采用**用户实参在前，逐个捕获值在后**的扁平布局。第 2 节队列示例的等价流程如下，伪代码中的函数名仅供说明。

~~~text
主请求
    先按源码顺序保存 prefix、done
    再保存 queue、7，并展开 args
    new Swoole\Thread("TypePHPGenerated\worker_42", queue, 7, 20, 22, prefix, done)

工作请求
    worker_42(...slots)                  // 注册到模块的内部函数
        K = 2                            // 编译期已知捕获数
        N = count(slots) - K             // 检查 N >= 0
        captures = slots[N .. N+K)
        arguments = slots[0 .. N)
        调用编译后的闭包体，绑定 captures 和 arguments
        检查返回值并交给 Swoole
~~~

这里的区间表示逻辑视图，无需再做一次序列化。每个共享对象必须是 Swoole 构造器的独立实参。把整个环境打成一个 PHP 数组会让共享对象进入普通数组序列化路径，导致传递失败。

需要隐式捕获 `$this` 时，建议在其他捕获之后追加一个独立对象槽，计入 K。箭头函数的普通捕获列表排除 `$this`，防止重复传输。工作请求在调用闭包体前检查恢复的实例是否与声明作用域兼容，将副本用作闭包体的 `$this`。生成的具名入口仍是全局内部函数。静态入口和无需实例的入口不分配该槽。第 3.1 节的 Counter 示例中 N 为 0，K 为 1。

- 内部函数使用按值的可变参数入口和独立 arginfo。调用闭包体时只用前 N 项绑定形参、默认值、额外实参和 `...$rest`。`func_num_args()`、`func_get_args()`、`func_get_arg()` 以用户实参为准，不能泄漏捕获槽位。
- `Std\Thread::getArguments()` 直接返回 Swoole 看到的原始输入，上例含尾部两个捕获值。无捕获时保持原始参数，无槽位时允许返回 `null`。业务代码应使用形参。若要求该静态方法也隐藏捕获，需另议 Swoole 入口协议，类型别名无法改写方法。
- 每个入口都是 PHP 可发现的内部符号。创建前检查该符号存在、是本模块注册的内部函数且处理器匹配。缺失必须就地失败，避免 Swoole 将未识别的名字当文件路径执行。入口自身检查工作线程上下文、输入长度和类型，拒绝主线程直接调用。名字和线程检查均不能充当访问权限。
- 父线程不创建待传输的 Zend Closure，不保存指向父栈、捕获对象、请求缓存或回调载体的指针。工作请求内新建的普通闭包继续走现有实现。提升后的入口必须是可发现的 Zend 内部函数，仅生成私有 C++ 符号无法被 Swoole 解析。

## 4. 值复制与资源共享

### 4.1 每个槽位的传递规则

**按值捕获与线程实参共用同一套规则**。数组和普通对象（含隐式捕获的 `$this`）均交给 Swoole 的内部函数入口执行 PHP 序列化。线程资源由 Swoole 识别和共享，别名不改变原生判定。

~~~php
$q = new Std\Thread\Queue();
$data = ['id' => 7];
$obj = new stdClass();
$obj->id = 8;

// 两种写法具有相同的传递语义。$data 和 $obj 各自复制，$q 共享。
$a = std::thread(function () use ($data, $obj, $q) {
    $q->push($data['id'] + $obj->id);
});
$a->join();
$b = std::thread(function ($data, $obj, $q) {
    $q->push($data['id'] + $obj->id);
}, $data, $obj, $q);
$b->join();

// 单独的编译失败用例
// std::thread(function () use (&$q) {});
// 错误：线程入口不能按引用捕获 $q，请使用 use ($q)。
~~~

| 输入 | 实参或按值捕获 | 工作函数返回值 |
| --- | --- | --- |
| `null`、布尔、整数、浮点、字符串 | Swoole 直接复制值，字符串按长度复制 | Swoole 序列化结果 |
| 普通 PHP 数组 | 内部函数入口按 PHP 序列化恢复为独立数组 | 允许，按 PHP 序列化 |
| PHP 可序列化对象，包括自定义序列化对象 | 允许，接收请求须能恢复对应类 | 允许，同样要求接收端可恢复 |
| 表中七类线程安全资源，包括 Atomic 的 Long 版本 | 单独占一个顶层槽位，底层资源共享 | 禁止，结果通道只传序列化数据 |
| Thread 本身、额外的 Closure、Generator、明确禁止序列化的对象 | 拒绝 | 拒绝 |
| 裸资源、流、原生 Socket、协程 Socket | 拒绝，不能隐式进入 Swoole 的描述符传递路径 | 拒绝 |
| 没有 PHP 序列化表示的原生指针、句柄或 C++ 存储 | 拒绝直接传递 | 拒绝 |

共享资源对象在两端的 PHP 包装实例各自属于本请求，由 Swoole 持有底层资源引用。替换 worker 的参数变量不会替换主线程的变量。通过它执行的队列、原子或锁操作对其他持有者可见。不能用 PHP 对象标识比较两个包装实例是否指向同一底层资源。

### 4.2 何时复制，何时执行用户代码

1. 先在闭包表达式求值点按值保存捕获，再从左到右求值并展开各实参。读取 `item()`、属性等临时视图时用 `php::copyValue()` 或等价的确定值拷贝，避免 C++ 消除复制后仍持有可写视图。禁止走动态调用的自动引用路径。
2. 普通变量即使在父请求已经是别名，也只读当前值。顶层解引用后不保留父请求的引用单元。数组按 PHP 写时复制规则保存，普通对象此时持有的是本请求的对象句柄。后续实参若修改该对象，序列化看到修改后的状态。后续实参把变量重新赋给新对象时，已捕获的仍是原对象。
3. 校验后按第 3 节的物理槽位顺序交给 Swoole。Swoole 在父请求中逐槽复制或序列化，然后启动线程。因此序列化钩子的执行顺序为显式实参在前、捕获在后。不得先调用一次 `serialize()` 探测可用性。失败前已经发生的求值和钩子副作用不回滚。
4. Swoole 在工作请求初始化后恢复数据，再调用具名入口。普通对象的后续修改仅作用于副本。结果在工作请求结束前序列化，父请求每次 `getResult()` 时重新反序列化。反序列化钩子可重复运行，不能假定多次读取返回同一对象。

每个普通槽位有独立的序列化上下文。同一对象在一个数组内出现两次，按 PHP 的同图语义处理。把同一对象分别放进两个实参，或同时用作实参和捕获，则分别复制。示例中两处引用在 worker 副本内仍有关联，主线程的 `$n` 保持 1。

~~~php
$n = std::any(1);
$pair = [&$n, &$n];
$t = std::thread(function (array $copy): int {
    $copy[0] = 9;
    return $copy[1];
}, $pair);
$t->join();
// 成功时 $t->getResult() 为 9，$n 为 1
~~~

### 4.3 可序列化的实际边界

- 复用 PHP 的 [serialize](https://www.php.net/manual/zh/function.serialize.php) 和 [unserialize](https://www.php.net/manual/zh/function.unserialize.php) 语义，包括循环对象、同图引用和自定义钩子。类无需实现额外接口。序列化能表示的状态由类的协议决定，不保证复制数据库连接、文件位置或进程外状态。
- 参数的 `__serialize()` / `__sleep()` 在父请求执行，`__unserialize()` / `__wakeup()` 在 worker 入口之前执行，返回对象的方向相反。类定义必须已注册或接收端此时能自动加载。只在 `main()` 安装的自动加载器不会自动出现在 worker，在闭包内 `require` 已经太晚。优先使用随 AOT 模块注册的类。
- 接收端缺类时 PHP 可能产生 `__PHP_Incomplete_Class`。入口对可见的此类值在执行用户体前报错。原生 `getResult()` 和任意对象内部状态仍遵循 PHP 行为，别名不能拦截。不能承诺仅凭发送端序列化成功就能在接收端完整还原。
- 对普通数组递归检查直接可见的禁传项，遍历须识别循环并限制栈使用。嵌在数组或对象序列化结果里的共享资源没有独立资源槽，拒绝序列化。普通对象可通过钩子省略本地资源、仅输出可恢复数据。不得反射遍历私有状态来替代对象协议，或重复调用钩子。PHP 对对象协议内部裸资源可能有损编码，应用须提供能恢复的表示。
- 已声明不支持序列化的类型在静态可知时诊断；动态对象由 PHP/Swoole 在真实传递时判定。不会把失败值替换为字符串、空数组或指针。以上约束适用于工厂及生成的返回路径，直接使用 Swoole 共享容器方法仍遵循其本身的数据协议。

## 5. 请求生命周期和失败处理

### 5.1 环境与启动

- 以 [项目支持的 PHP 版本](../../composer.json) 8.4/8.5 ZTS 为目标。目标 PHP、PHPX 和扩展须匹配版本、ABI 和线程模式。检查目标 SDK，生成物再以 ZTS 编译条件兜底，不能只读取运行 tpc 的宿主 PHP 配置。编译器进程无需加载 Swoole。
- [Swoole 6.3.0](https://github.com/swoole/swoole-src/releases/tag/v6.3.0) 已引入内部函数入口和序列化结果。建议首版支持 6.3 系列从 **6.3.2** 起的补丁版，验收覆盖 6.3.2 和 6.3.3。[6.3.1 的取值逻辑](https://github.com/swoole/swoole-src/blob/v6.3.1/ext-src/swoole_thread.cc) 未显式恢复顶层 `null`，[6.3.2](https://github.com/swoole/swoole-src/blob/v6.3.2/ext-src/swoole_thread.cc) 已处理。此建议只对线程功能生效，不提高现有 async 的最低版本。
- Swoole 需启用 `--enable-swoole-thread`。目标项目声明 `swoole` 模块依赖。启动时验证版本、线程类、方法和全部共享资源类，检查别名冲突。只有扩展名或只有 ZTS 均不充分。能力不足时在进入 `main()` 前给出期望条件和实际版本，禁止降级为串行、协程或脚本入口。
- PHPX 要具备持久项目模块注册、独立应用入口、请求局部状态及不可变字面量修复。以能力和集成验证为准，避免单凭包版本推定。参见[三平台测试记录](../../.github/integration/swoole-thread/RESULTS.md)。

### 5.2 启动和回收顺序

| 阶段 | 执行者和动作 |
| --- | --- |
| 模块启动 | Embed 在 Zend 持久模块启动期注册项目函数表，Swoole 类就绪后安装别名。注册信息只读 |
| 主请求 | 完成 RINIT 后只运行一次应用入口。每次创建都先保存输入并检查入口，再调用原生构造器 |
| 工作请求 | Swoole 建立线程、初始化 TSRM 和 PHP 请求。项目 RINIT 仅初始化本请求。Swoole 随后恢复参数并调用内部函数 |
| 结束 | 工作函数正常返回后 Swoole 序列化结果。执行关闭回调、RSHUTDOWN、线程局部清理，再发布退出状态 |
| 父请求 | 对所有已启动线程完成回收。先看退出状态，再读取结果。最后由宿主关闭主请求和模块 |

工作请求不能再次运行 `main()`。RINIT 早于参数恢复，不能用 `getArguments()` 是否为空判断当前线程。项目全局变量、静态变量、闭包环境、原生根、调用缓存及嵌入流包装器按请求隔离。主线程初始化的业务状态可通过实参、闭包捕获或共享资源传入。环境变量、文件系统和进程级扩展状态仍需自行协调。

### 5.3 原生控制接口

- `join(): bool` 等待可 join 的线程退出，成功返回 `true`。已回收或已分离时返回 `false`。`joinable()` 说明还可回收，`isAlive()` 说明仍在运行，已经结束的线程仍可能可回收。`join()` 没有超时参数。
- `getExitStatus(): int` 在退出后读取。`join()` 成功只说明回收成功。未捕获异常按 Swoole 的工作请求错误处理，不在父线程重抛异常对象。业务错误可返回可序列化的结果或使用队列通知。`exit(0)` 和正常返回 `null` 单凭状态和结果可能无法区分。
- `getResult(): mixed` 在仍运行时会报错。建议成功 join 且退出码为零后读取。`void` 按无有效载荷处理。若需要可区分的完成信号，显式返回约定结构。
- 释放最后一个仍可 join 的原生对象时 Swoole 会尝试 join，可能阻塞。建议显式保留句柄并在 `finally` 中回收每个已启动的线程。批量启动中途失败时先让已启动者退出等待，再逐个 join，最后处理错误。
- 别名保留 `detach()`，不会提供自动托管或取消。分离后仍须在主请求退出前保证工作线程完成。[Swoole 6.3.3 的主请求关闭逻辑](https://github.com/swoole/swoole-src/blob/v6.3.3/ext-src/swoole_thread.cc#L588-L612) 检测到活动线程时可能终止进程，退出码为 200。不要依赖析构次序清场。

### 5.4 诊断边界

| 失败位置 | 行为与可观察结果 |
| --- | --- |
| 编译期 | 指向具体捕获、形参、实参或返回位置。显示变量名或序号、原因及可行改法。硬性引用错误不得延迟到运行期 |
| 父请求求值或校验 | 保留原异常。动态禁传值报 `TypeError`，指出捕获名或参数位置和可见数组路径。未创建线程 |
| 构造器序列化、创建系统线程 | 传播 PHP 或 Swoole 的异常，释放临时值，无可用句柄。不重复执行用户钩子 |
| 工作请求初始化、恢复参数、绑定类型 | 失败时不得带着错误数据执行用户体。父请求负责 join 并检查状态。反序列化钩子早于入口，必须用真实引擎验证失败路径 |
| 工作函数异常、非法返回、结果序列化失败 | 工作请求失败，保留原生日志和退出状态，后续工作请求应能继续启动。显式 `exit($code)` 按原生状态处理 |
| 父请求恢复返回对象 | `getResult()` 在调用方执行恢复，异常由调用方处理，不改写已结束线程的状态 |

## 6. 编译器集成方案

| 现有位置 | 计划职责 |
| --- | --- |
| [Parser](../../parser/src/Parser.php)、[AsyncLowering](../../parser/src/AsyncLowering.php) | 复用静态调用语法和 `std` 识别规则。独立标记线程工厂，保留闭包 AST 和源码范围，不加入 async 工厂表 |
| [Preprocessor](../../src/Preprocessor.php)、[AstCache](../../src/Build/AstCache.php) | 在普通闭包优化前检查首个实参的原始节点类型和展开标志，再检查入口修饰符及引用标记，解析类型别名和依赖，记录每个调用点。缓存命中也要恢复相同信息，AST 结构变化时更新缓存版本 |
| [ClosureGenerator](../../src/Generator/ClosureGenerator.php)、[LocalClosureAnalyzer](../../src/Analysis/LocalClosureAnalyzer.php) | 复用捕获分析、作用域、严格参数绑定及闭包体生成。分析实例依赖与 `static` 边界，在工作请求中绑定恢复的副本。禁止复用父请求的实例绑定、普通闭包的引用降级和局部 lambda 优化 |
| [FuncCallOptimizer](../../src/Optimizer/FuncCallOptimizer.php) | 参数内省使用用户实参范围，测试默认值、额外实参和捕获并存 |
| [CompilerBase](../../src/CompilerBase.php)、[Translator](../../src/Translator.php) | 单独记录线程依赖并合并去重。将入口写入 `ext_functions`，保留严格调用标志，避免被 native-only 签名过滤、裁剪或链接删除。安装别名并复用主线程入口保护 |

检测直接工厂调用以及解析后对 `Std\Thread` 系列的静态类型使用，包括只创建共享容器的程序。动态拼接类名不能让编译器推导依赖。未使用线程特性的程序保持原有 NTS 支持、依赖和启动行为。不得改变现有直接调用 `Swoole\Thread` 的程序。

工厂调用点保存原始位置、词法作用域、参数和返回类型、捕获顺序、入口符号。准备阶段和生成阶段须得到同一布局。类型信息只做提前拒绝和推断，不能依赖编译器宿主加载目标扩展。校验与值拷贝应遵循 [PHPX 抽象边界](COMPATIBILITY_POLICY.md)，不在项目业务代码中暴露 Zend 存储细节。

## 7. 与其他执行模式的关系

- **独立线程程序**不启用 async 驱动，不额外运行事件循环。建议允许 worker 再启动自己的 worker，各创建方负责回收直接子线程。每次启动都是新的请求，禁止隐式建立线程池。
- **与 [async](ASYNC.md) 同用**时，仅已有 async 特性触发主请求驱动。在创建线程前完成进程级 Hook 设置，活动线程期间不切换。worker 不自动重跑主请求的协程入口。首版不承诺自动在 worker 内启动 async 任务所需的驱动。原生阻塞调用可能阻塞同一线程上的其他协程，不能让 worker 等待被 join 阻塞的主协程。组合行为需独立验证。
- **ext 预留**同一套内部入口和别名注册，宿主承担应用入口和退出收尾。未来先验证 ZTS CLI 持久加载、跨模块别名复用、多个扩展的符号隔离、宿主请求关闭前回收线程。现有 ext 探针不等于开放工厂支持。
- 首版对 ext、lib、其他 SAPI、Nano、WASI 等不满足 bin Embed 条件的目标，在使用新特性时给出编译诊断。保留原生 Swoole API 的现有支持范围。

## 8. std 泛型容器专议，暂不定案

`Std\Thread\Map` 和 `Std\Thread\ArrayList` 属于 Swoole 共享资源。`std::map<K,V>` 等属于 [TypePHP 泛型容器](TYPE_ANNOTATIONS.md)。同名用途不能推导出相同的线程语义。

| 待评估方案 | 需要解决的问题 |
| --- | --- |
| 应用显式导出普通值，worker 按需重建 | 最容易检查边界。用户负责恢复形状、键类型和元素约束 |
| 编译器生成同类型的独立快照 | 确定跨槽位的类型元数据、定长维度、排序、嵌套对象、错误定位、额外内存和编解码开销 |
| 提供单独的泛型共享适配 | 先定义同步、迭代、引用失效和资源寿命。不能把现有 C++ 容器地址直接交给另一请求 |

后续需分别评估 C++ 存储的 array、vector、map、orderedMap，PHPX Box、含 Native Object 的容器，以及保留 Zend Array 的 list、dict。即使底层可复制为数组，也要决定是否保留泛型约束。线程内独立创建和使用本地容器与跨线程传输分开评审。决策前不生成隐式传输路径。

## 9. 验收计划

已有[线程兼容性套件](../../.github/integration/swoole-thread/README.md)覆盖独立请求和共享资源。[内部入口探针](../../.github/integration/swoole-thread/internal-entry/main.php)覆盖具名函数、静态方法、参数、结果和关闭回调。保留这些基线，新增测试从 `std::thread` 源码开始，禁止用解释执行的同名函数或临时脚本代替 AOT 入口。

| 层次 | 必测场景和通过条件 |
| --- | --- |
| 编译期函数 | 直接匿名函数和箭头函数的普通、静态两种形式均通过。缺少入口、展开提供入口、闭包变量、返回闭包的调用及一等可调用表达式均编译失败 |
| 实例捕获 | 两种非静态入口验证私有属性读写、方法派发、嵌套闭包共用副本、每次启动独立复制、原实例不变。重复使用 `$this` 只序列化一次，未使用时零次。覆盖不可序列化实例及恢复失败 |
| 静态入口 | `static function` 和 `static fn` 可按值捕获其他变量，允许父线程把 `$this->value` 作为参数。直接或经嵌套闭包依赖外层 `$this` 均编译失败。独立类方法的 `$this` 不误报 |
| 编译诊断 | `use (&$x)` 对标量、数组、普通对象和 Queue 均失败，包括变量未被使用、仅被读取和不可达调用点。引用形参、引用返回、`std::ref`、动态入口、显式 `use ($this)`、无实例上下文使用 `$this`、生成器和不支持的目标分别报错。普通非线程闭包保持原行为 |
| 代码生成 | 入口已注册且名字稳定，无父请求指针，无脚本文件依赖。同一行多个闭包、不同命名空间、缓存命中、移除最后一个调用点、仅使用别名、未使用线程的 NTS 项目 |
| 参数和词法作用域 | 零参数、额外参数、默认值、变长参数、多个展开、箭头遮蔽、嵌套闭包、私有静态访问、魔术常量。比较形参、`func_get_args()` 和原始 `getArguments()`。后续实参改变早先变量时验证读取时机和求值次数 |
| 按值捕获与显式传参 | 两条路径运行同一组数据。顶层 `null`、二进制字符串、嵌套数组、同图别名、循环图、已是引用的变量、跨槽位重复对象。检查副本内部关系和父请求未被写回 |
| 对象序列化 | 编译类、扩展可序列化对象、自定义钩子、参数与结果双向传输。断言钩子所在请求、次数、顺序，覆盖发送和接收各阶段抛异常、缺类、资源和嵌套共享句柄 |
| 共享对象 | 每类分别经按值捕获和显式参数传入。检查锁保护的不变量、两种原子数、队列通知和超时、Map 的原子更新、ArrayList 并发追加数量、屏障和句柄释放。验证原名与别名相互通过类型检查 |
| 退出和隔离 | 先退出再 join、重复 join、提前读结果、返回 `null`、异常、`exit`、分离、启动中途失败、嵌套启动、多轮请求、主入口只执行一次。确认请求清理、进程退出码和活动线程数恢复基线 |
| 平台和依赖 | PHP 8.4/8.5 ZTS，Linux、macOS、Windows，bin 和有嵌入资源的 bin。检查 NTS、缺扩展、版本不满足、未启用 thread、别名冲突。对混用 async 单独检查 Hook 与退出顺序 |

多线程集成用例在带超时的独立进程中运行，使用同步原语约定顺序，避免依赖睡眠或输出排列。必须同时检查断言和进程退出，无法启动、超时和异常退出不计通过。测试中的 worker 并发与构建并发分开管理，构建遵循 [AGENTS.md](../../AGENTS.md)。

实施后的发布前置条件是用目标补丁版验证反序列化钩子抛错时用户体没有被执行，失败线程可回收且下一个线程可正常工作。若原生路径做不到，先记录最小复现并重新评审引擎版本或修复方案，不能靠重复序列化规避。

## 10. 首版边界

1. 要求 ZTS PHP、Embed 和启用线程支持的 Swoole 6.3.x，最低补丁版本为 6.3.2。
2. 支持位置参数和整数键 PHP 数组展开。命名参数和 Traversable 展开暂不支持。
3. 捕获槽位排在显式参数后面。原生 `getArguments()` 可见捕获值，闭包形参和 `func_get_args()` 只见用户实参。
4. 沿用原生构造器、`detach()`、退出码和结果读取行为，允许嵌套线程。worker 不自动启动 async 驱动。
5. std 泛型容器的专用传输协议继续独立评审。首版不传递 C++ 容器存储，已有 PHP 数组表示的数据按普通数组传输。

### 核对依据

- [Swoole 6.3.3 入口解析和参数传输](https://github.com/swoole/swoole-src/blob/v6.3.3/ext-src/swoole_thread.cc#L229-L380)、[请求执行与回收](https://github.com/swoole/swoole-src/blob/v6.3.3/ext-src/swoole_thread.cc#L689-L830)、[共享对象分流](https://github.com/swoole/swoole-src/blob/v6.3.3/ext-src/swoole_thread.cc#L956-L1042)。
- [PHP 序列化调用](https://github.com/swoole/swoole-src/blob/v6.3.3/ext-src/php_swoole.cc#L610-L641)、[线程类及共享类签名](https://github.com/swoole/swoole-src/tree/v6.3.3/ext-src/stubs)、[Queue 等待与通知](https://github.com/swoole/swoole-src/blob/v6.3.3/ext-src/swoole_thread_queue.cc)、[Runtime Hook 限制](https://github.com/swoole/swoole-src/blob/v6.3.3/ext-src/swoole_runtime.cc)。
