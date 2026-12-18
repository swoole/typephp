--TEST--
Async results and exceptions expose Std types in AOT and at runtime
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Std\BadRouteException;
use Std\Channel;
use Std\Latch;
use Std\Promise;
use Std\Router;
use Std\Socket;
use Std\TimeoutException;

function inspectTypes(Channel $channel, Latch $latch, Socket $socket, Router $router, Promise $promise): void
{
    echo get_class($channel), "\n", get_class($latch), "\n", get_class($socket), "\n";
    echo get_class($router), "\n", get_class($promise), "\n";
    try {
        $channel->pull(0.0);
    } catch (TimeoutException $error) {
        echo get_class($error), "\n";
    }
    $router->get('/item', function ($req, $resp) {});
    $router->get('/item', function ($req, $resp) {});
    try {
        $router->listen('127.0.0.1:0');
    } catch (BadRouteException $error) {
        echo get_class($error), "\n";
    }
}

function main(): void
{
    $socket = std::socket(AF_INET, SOCK_STREAM);
    $task = async { return 42; };
    inspectTypes(std::chan(1), std::latch(0), $socket, std::router(), $task);
    $socket->close();
    await $task;
    var_dump($task);
}
?>
--EXPECT--
Std\Channel
Std\Latch
Std\Socket
Std\Router
Std\Promise
Std\TimeoutException
Std\BadRouteException
int(42)
