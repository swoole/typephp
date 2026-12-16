--TEST--
std::chan preserves false and null, supports nonblocking operations and drains on close
--SKIPIF--
<?php if (!extension_loaded('swoole')) die('skip requires Swoole'); ?>
--FILE--
<?php
use TypePhp\Async\TimeoutException;

function main(): void
{
    try {
        std::chan(0);
    } catch (ValueError $e) {
        echo "invalid capacity\n";
    }
    $chan = std::chan(2);
    try {
        $chan->pull(0.0);
    } catch (TimeoutException $e) {
        echo "empty\n";
    }
    var_dump($chan->push(false), $chan->push(null, 0.0));
    try {
        $chan->push(3, 0.0);
    } catch (TimeoutException $e) {
        echo "full\n";
    }
    var_dump($chan->pull(), $chan->close(), $chan->pull());
    try {
        $chan->pull();
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $chan->push(1);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
}
?>
--EXPECT--
invalid capacity
empty
bool(true)
bool(true)
full
bool(false)
bool(true)
NULL
Channel is closed
Channel is closed
