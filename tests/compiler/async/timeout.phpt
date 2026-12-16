--TEST--
Timed channel operations and a suspended latch preserve the next valid result
--SKIPIF--
<?php if (!extension_loaded('swoole')) die('skip requires Swoole'); ?>
--FILE--
<?php
use TypePhp\Async\TimeoutException;

function producer(object $channel, object $latch): void
{
    try {
        $channel->push(3, 0.005);
        $latch->done('status', 'unexpected');
    } catch (TimeoutException $e) {
        $latch->done('status', 'push timeout');
    }
}

function main(): void
{
    $channel = std::chan(1);
    try {
        $channel->pull(0.005);
    } catch (TimeoutException $e) {
        echo "pull timeout\n";
    }
    $channel->push(false);
    $latch = std::latch(1);
    async producer($channel, $latch);
    $result = $latch->wait();
    echo $result['status'], "\n";
    var_dump($channel->pull());
    $channel->push(null);
    var_dump($channel->pull());
}
?>
--EXPECT--
pull timeout
push timeout
bool(false)
NULL
