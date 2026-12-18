--TEST--
Router options, listener validation and shutdown have separate lifetimes
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
function main(): void
{
    try {
        std::router(['ssl' => true]);
    } catch (ValueError $e) {
        echo "server setting rejected\n";
    }
    try {
        std::router(['chunk_size' => 0]);
    } catch (ValueError $e) {
        echo "invalid chunk size\n";
    }
    $app = std::router();
    $app->shutdown();
    try {
        $app->listen(65536);
    } catch (ValueError $e) {
        echo "invalid port\n";
    }
    var_dump($app->port());
    $app->get('/', function ($req, $resp) { $resp->end('ok'); });
    $running = async $app->listen('127.0.0.1:0');
    try {
        $port = $app->port();
        var_dump($port > 0, $running->isCompleted());
        try {
            $app->get('/late', function ($req, $resp) {});
        } catch (LogicException $e) {
            echo "registration closed\n";
        }
        try {
            $app->listen('127.0.0.1:0');
        } catch (LogicException $e) {
            echo "already listening\n";
        }
    } finally {
        $app->shutdown();
    }
    await $running;
    $app->shutdown();
    var_dump($running, $app->port() === $port);
}
?>
--EXPECT--
server setting rejected
invalid chunk size
invalid port
int(0)
bool(true)
bool(false)
registration closed
already listening
bool(true)
bool(true)
