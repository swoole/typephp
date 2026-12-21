# 异步程序

异步接口只支持使用 Embed SAPI 的 `bin` 程序。使用 `async`、`await`、`std::chan()`、`std::latch()`、`std::socket()` 或 `std::router()` 中的任何一项，编译器都会为程序声明 `swoole` 扩展依赖。运行程序前请确保目标 PHP 环境加载了 Swoole 6.3.0 或更高版本。编译器本身无需加载该扩展。

程序启动时启用 Swoole 协程 Hook，在入口协程中调用 `main()` 或 `main($argc, $argv)`，并在协程外调用一次 `Swoole\Event::wait()`。入口函数返回后，事件循环继续处理未完成的异步 I/O。应用代码无需手动运行事件循环。协程在同一个线程上协作执行，长时间的计算和未被 Hook 的阻塞操作仍会阻塞其他任务。

需要声明参数或返回值类型时，使用 `Std\Promise`、`Std\Channel`、`Std\Latch`、`Std\Socket` 和 `Std\Router`。这些对象管理运行中的任务或资源，只能通过普通赋值共享，禁止克隆、序列化和反序列化。

在 macOS 上，TypePHP 会在创建第一个协程前启用 `kqueue`。多个路由器可以在同一进程内分别监听端口。不要在此事件循环中使用依赖跨进程 Unix socket 通信的 Swoole 进程模式。

## 启动与等待

```php
function main(): void
{
    $a = async strlen('hello');
    $b = async strlen('typephp');
    $copy = $a;
    await $a, $b;
    var_dump($a, $b, $copy->isCompleted());
    await $copy;
    var_dump($copy);
}
```

接收者、动态方法名和参数在启动任务前依次求值一次。不要依赖引用参数写回。接收变量使用 `var` 存储，即使任务立即完成，变量仍持有 Promise。执行 `await` 时才用结果替换指定变量。普通赋值共享 Promise，每个副本可独立取得结果。

可以复用变量名。给变量赋一个新的 Promise 后，就能再次等待。提前覆盖变量不会取消原来的任务。要保留原任务的结果，请在覆盖前把 Promise 复制给另一个变量。

```php
$p = async strlen('hello');
$data['task'] = $p;
$p = async strlen('typephp');
await $p;                 // 7
$first = $data['task'];
await $first;             // 5，数组中仍是 Promise
```

`async` 的赋值目标和 `await` 的操作数都必须是简单变量。要把结果存入对象属性或数组元素，先用变量等待，再把结果写回。编译器检查变量的静态类型。固定为 `int`、`float`、`stream` 等类型的变量不能用于 `await`。普通函数返回的 `mixed` 值也可以持有 Promise。运行时会在每次等待前检查当前的值，如果它不是 Promise，就抛出 `TypeError`。按值把 Promise 传给其他函数后，函数内的 `await` 不会改变调用方的变量。

不需要返回值时可直接写 `async process($data);`。**任务必须自行捕获可以恢复的异常。** 未捕获的任务异常会终止整个进程，外层的 `try/catch` 和 `await` 无法接管该异常。

## 等待超时与取消任务

`$task->wait()` 直接返回结果，保留原来的 Promise，可以重复调用。传入秒数可以限制这一次等待的时长。即使结果是 `false` 或 `null`，也能通过 `Std\TimeoutException` 区分超时。

```php
function main(): void
{
    $task = async {
        try {
            sleep(5);
            return 'done';
        } catch (Std\CanceledException $e) {
            return 'canceled';
        }
    };

    try {
        $result = $task->wait(0.1);
    } catch (Std\TimeoutException $e) {
        $task->cancel();
        $result = $task->wait();
    }
    echo $result, "\n";
}
```

- `wait(float $timeout = -1): mixed` 省略参数或传 `-1` 表示一直等待，传 `0` 立即检查，正数允许小数。其他负数、无穷大和 `NAN` 会抛出 `ValueError`。超时只结束当前等待，不会取消任务，也不会影响其他等待者。
- `cancel(): bool` 首次成功发出取消请求时返回 `true`，重复取消或任务已经结束时返回 `false`。它中断可取消的 I/O 等待，并在目标任务中抛出 `Std\CanceledException`。它无法抢占正在运行的 CPU 密集计算。
- **必须在目标任务中处理取消异常。** 可以在 `catch` 中返回备用结果，在 `finally` 中释放资源。未捕获时整个进程退出，外层无法代为捕获。取消请求返回时任务可能还在清理，使用 `wait()` 或 `await` 等到任务结束并取得它返回的结果。

## 异步代码块

```php
function main(): void
{
    $n = 10;
    $task = async {
        usleep(1000);
        $n++;
        return $n;
    };
    $n = 20;
    await $task;
    var_dump($task, $n);  // int(11), int(20)
}
```

代码块相当于独立的匿名函数。任务启动时自动按值捕获用到的外部变量，块内定义的局部变量不会进入外层作用域。即使外部变量本身是引用，任务也只取得它当时的值。捕获 PHP 对象时复制的是对象句柄，因此对象的属性修改仍然可见。

直接捕获 `std::vector`、`std::array`、`std::map` 或 `std::orderedMap` 时，任务会复制容器，修改副本不会改变原容器。复制大型容器会产生额外开销。与普通 Zend 闭包一样，代码块不能捕获 Native Object 或包含 Native Object 的容器。

`return` 只结束当前任务。没有返回值时，`await` 得到 `null`。不需要等待结果时可以单独写 `async { logEvent(); }`。赋值形式的右花括号后需要分号。

## 通道

```php
function main(): void
{
    $channel = std::chan(1);
    $channel->push(false);
    var_dump($channel->pull());
    try {
        $channel->pull(0.01);
    } catch (Std\TimeoutException $e) {
        echo "timeout\n";
    }
    $channel->close();
}
```

`std::chan($capacity)` 要求容量为正整数。`push($data, $timeout)` 成功返回 `true`，`pull($timeout)` 返回原始数据，包括 `false` 和 `null`。两个操作的超时都以秒为单位，支持小数。省略或传 `-1` 表示一直等待，`0` 表示立即尝试。超时会抛出 `Std\TimeoutException`。

`close()` 第一次关闭返回 `true`，再次关闭返回 `false`。关闭后可以继续读完队列中的数据。向已关闭的通道写入或在读空后继续读取会抛出 `RuntimeException`。

## 按键收集结果

```php
function main(): void
{
    $items = ['a' => 'first', 'b' => 'second'];
    $latch = std::latch(count($items));
    foreach ($items as $key => $item) {
        async (function () use ($latch, $key, $item) {
            $latch->done($key, strlen($item));
        })();
    }
    $results = $latch->wait();
    var_dump($results['a'], $results['b']);
}
```

`std::latch($count)` 要求计数为非负整数。每次 `done($key, $value)` 先保存结果，再将计数减一。计数归零后唤醒所有等待者。`wait()` 按投递顺序返回关联数组，可以重复调用。初始计数为零时立即返回空数组。

`$latch->wait(0.5)` 最多等半秒，超时会抛出 `Std\TimeoutException`。超时参数与 Promise 相同。已经提交的结果和剩余计数都会保留，可以稍后再次等待。

键按 PHP 数组规则判重。重复键和超额投递会抛出 `LogicException`，不改变计数。每个任务都应恰好投递一次，包括已捕获业务异常的路径，否则等待者可能无法继续执行。

## TCP 套接字

```php
function main(): void
{
    $server = std::socket(AF_INET, SOCK_STREAM);
    try {
        if (!$server->bind('127.0.0.1', 9501) || !$server->listen()) {
            return;
        }
        $client = $server->accept(5.0);
        if ($client !== false) {
            $client->send("hello\n", 1.0);
            $client->close();
        }
    } finally {
        $server->close();
    }
}
```

`std::socket($domain, $type, $protocol = 0)` 创建协程套接字。上例只处理一个连接。需要并发服务多个连接时，可在循环中调用 `accept()`，为每个连接启动 `async handle_client($client);`。

| 方法 | 行为 |
| --- | --- |
| `bind($address, $port = 0)`、`listen($backlog = 512)` | 返回是否成功。端口为零时系统分配临时端口 |
| `getsockname()` | 返回本地地址信息，失败返回 `false` |
| `accept($timeout = 0)` | 返回同一封装类型的连接，失败返回 `false` |
| `connect($host, $port = 0, $timeout = 0)` | 返回是否连接成功 |
| `recv($length = 65536, $timeout = 0)` | 返回收到的字符串，TCP 对端正常断开时返回空字符串，失败返回 `false` |
| `send($data, $timeout = 0)` | 返回实际发送字节数，可能短写，失败返回 `false` |
| `close()` | 关闭套接字并返回是否成功 |

套接字超时使用秒，默认值 `0` 沿用 Swoole 的套接字超时设置。收发时应检查返回值，按协议需要处理分段接收和短写。

## HTTP 服务

用 `std::router()` 创建路由器，注册路由后调用 `listen()` 才会监听端口。下面的程序在本机监听 9501 端口。请求 `GET /api/user/42?id=7` 时，响应正文为 `user 42`。

```php
<?php
use Std\Http\Request;
use Std\Http\Response;

function main(): void
{
    $app = std::router();
    $app->get('/path', function ($req, $resp) {
        $resp->end('hello world');
    });
    $app->group('/api', function ($api) {
        $api->get('/user/{id:\d+}', function (Request $req, Response $resp) {
            $resp->end('user ' . $req->param('id'));
        });
    });
    $app->listen('127.0.0.1:9501');
}
```

编译器内置 FastRoute。只有用到 `std::router()` 才会将路由代码编译进程序，项目无需通过 Composer 安装 FastRoute。

### 请求与响应

每个匹配的请求都有一对独立的 `Std\Http\Request` 和 `Std\Http\Response` 对象。中间件和路由处理器共享这一对对象。可以省略回调参数的类型声明。上例中 `$req->param('id')` 为 `'42'`，`$req->query('id')` 为 `'7'`，两者互不覆盖。

| Request 方法 | 返回值 |
|---|---|
| `method()`、`path()` | HTTP 方法、已解码且不含查询字符串的路径 |
| `param($name, $default = null)` | 路径参数字符串，缺失时返回默认值 |
| `query($name, $default = null)`、`post($name, $default = null)` | 查询参数、表单字段，支持数组值 |
| `header($name, $default = null)`、`cookie($name, $default = null)` | 请求头或 Cookie，头名称不区分大小写 |
| `file($name)` | 上传文件信息数组，缺失时返回 `null` |
| `body()`、`json()` | 原始正文、按需解码并缓存的 JSON 值。JSON 对象解码为关联数组 |

```php
$app->post('/items', function (Request $req, Response $resp) {
    try {
        $data = $req->json();
    } catch (\JsonException $e) {
        $resp->status(400)->end('Invalid JSON');
        return;
    }
    $resp->status(201)->header('X-Result', 'created')->json($data);
});
```

在 `listen()` 前添加以上路由。`status()`、`header()`、`cookie()` 成功时返回当前响应，失败时抛出 `RuntimeException`。`write($data)` 可分段写入，`end($body = '')` 结束响应。`json($data, $flags = 0)` 编码成功后设置 `Content-Type: application/json` 并结束响应。默认情况下，JSON 编解码错误抛出 `JsonException`。

`redirect($location, $code = 302)` 用于重定向，`sendFile($filename, $offset = 0, $length = 0)` 发送文件。写入和发送方法返回布尔值。用 `isWritable()` 检查响应是否仍可写。需要驱动专有功能时，可通过 `$req->raw()` 和 `$resp->raw()` 取得原始 Swoole 对象。

### 监听与路由

- `std::router(array $options = [])` 只配置路由。可选的 `chunk_size` 是正整数，表示 FastRoute 每组正则合并的动态路由目标条数，默认 10。静态路由不受影响。
- `$app->listen(int|string $address, array $options = []): bool` 创建 HTTP 服务并在当前协程中运行。整数 `9501` 或字符串 `:9501` 监听 `0.0.0.0` 的 9501 端口。IPv6 地址写作 `[::1]:9501`。端口为 `0` 时由系统分配，服务启动后可通过 `$app->port()` 读取。
- `listen()` 的第二个参数传给 `Swoole\Coroutine\Http\Server::set()`，其中 `ssl` 和 `reuse_port` 也用于构造服务器。
- 使用 `get`、`post`、`put`、`patch`、`delete`、`head`、`options` 注册单个方法。多个方法可用 `match(['GET', 'POST'], $path, $handler)`，任意方法可用 `all($path, $handler)`。未注册 `HEAD` 时会尝试 `GET`。
- 路径使用 FastRoute 语法，支持 `/{id:\d+}` 等约束和 `/items[/{id}]` 等可选后缀。`group()` 为组内路由添加路径前缀。
- `use(function ($req, $resp, $next) { $next(); })` 为之后注册的路由添加中间件，按注册顺序执行。调用一次 `$next()` 继续处理，也可以直接结束响应。组内添加的中间件仅在该组生效。
- 路由表在绑定端口前校验并生成。相同方法和路径重复注册时，`listen()` 会抛出 `Std\BadRouteException`。成功绑定后不能再注册路由或重复监听。其他协程或回调可以调用 `$app->shutdown()` 停止服务。
- 路径不存在返回 404，方法不匹配返回 405 并附带 `Allow` 响应头。处理器或中间件抛出的异常会记入日志，响应仍可写时返回 500。
