# 异步程序

异步接口只支持使用 Embed SAPI 的 `bin` 程序。使用 `async`、`await`、`std::chan()`、`std::latch()`、`std::socket()` 或 `std::router()` 中的任何一项，编译器都会为程序声明 `swoole` 扩展依赖。运行程序前请确保目标 PHP 环境加载了 Swoole。编译器本身无需加载该扩展。

程序启动时启用 Swoole 协程 Hook，在入口协程中调用 `main()` 或 `main($argc, $argv)`，并在协程外调用一次 `Swoole\Event::wait()`。入口函数返回后，事件循环继续处理未完成的异步 I/O。应用代码无需手动运行事件循环。协程在同一个线程上协作执行，长时间的计算和未被 Hook 的阻塞操作仍会阻塞其他任务。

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

不需要返回值时可直接写 `async process($data);`。**任务必须自行捕获可以恢复的异常。** 未捕获的任务异常会终止整个进程，外层的 `try/catch` 和 `await` 无法接管该异常。

## 通道

```php
function main(): void
{
    $channel = std::chan(1);
    $channel->push(false);
    var_dump($channel->pull());
    try {
        $channel->pull(0.01);
    } catch (TypePhp\Async\TimeoutException $e) {
        echo "timeout\n";
    }
    $channel->close();
}
```

`std::chan($capacity)` 要求容量为正整数。`push($data, $timeout)` 成功返回 `true`，`pull($timeout)` 返回原始数据，包括 `false` 和 `null`。两个操作的超时都以秒为单位，支持小数。省略或传 `-1` 表示一直等待，`0` 表示立即尝试。超时会抛出 `TypePhp\Async\TimeoutException`。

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

## HTTP 服务 `std::router($address, $options = [])`

先注册路由，再调用 `start()`。下面的程序在本机监听 9501 端口。请求 `GET /api/user/42?id=7` 时，响应正文为 `user 42`。

```php
<?php
function main(): void
{
    $app = std::router('127.0.0.1:9501');
    $app->get('/path', function ($req, $resp) {
        $resp->end('hello world');
    });
    $app->group('/api', function ($api) {
        $api->get('/user/{id:\d+}', function ($req, $resp) {
            $resp->end('user ' . $req->server['route_params']['id']);
        });
    });
    $app->start();
}
```

回调直接接收 `Swoole\Http\Request` 和 `Swoole\Http\Response`。路径参数保存在 `$req->server['route_params']`，值为字符串。上例中路径参数 `id` 是 `'42'`，查询参数 `$req->get['id']` 仍为 `'7'`。使用 `$resp->end()` 结束响应。

- `:9501` 监听 `0.0.0.0` 的 9501 端口。IPv6 地址写作 `[::1]:9501`。端口为 `0` 时由系统分配，服务启动后可通过 `$app->port()` 读取。
- `$options` 传给 `Swoole\Coroutine\Http\Server::set()`，其中 `ssl` 和 `reuse_port` 也用于构造服务器。
- 使用 `get`、`post`、`put`、`patch`、`delete`、`head`、`options` 注册单个方法。多个方法可用 `match(['GET', 'POST'], $path, $handler)`，任意方法可用 `all($path, $handler)`。未注册 `HEAD` 时会尝试 `GET`。
- 路径使用 FastRoute 语法，支持 `/{id:\d+}` 等约束和 `/items[/{id}]` 等可选后缀。`group()` 为组内路由添加路径前缀。
- `use(function ($req, $resp, $next) { $next(); })` 为之后注册的路由添加中间件，按注册顺序执行。调用一次 `$next()` 继续处理，也可以直接结束响应。组内添加的中间件仅在该组生效。
- `start()` 在当前协程中运行，路由表在启动时生成一次，启动后不能再注册。其他协程或回调可以调用 `$app->shutdown()` 停止服务。
- 路径不存在返回 404，方法不匹配返回 405 并附带 `Allow` 响应头。处理器或中间件抛出的异常会记入日志，响应仍可写时返回 500。
