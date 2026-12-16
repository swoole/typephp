--TEST--
std::latch counts unique keys, wakes waiting tasks and keeps results across waits
--SKIPIF--
<?php if (!extension_loaded('swoole')) die('skip requires Swoole'); ?>
--FILE--
<?php
function waitForBatch(object $latch): array
{
    return $latch->wait();
}

function main(): void
{
    try {
        std::latch(-1);
    } catch (ValueError $e) {
        echo "invalid count\n";
    }
    $empty = std::latch(0);
    var_dump($empty->wait());
    $latch = std::latch(2);
    $a = async waitForBatch($latch);
    $b = async waitForBatch($latch);
    $latch->done("item", null);
    try {
        $latch->done("item", "duplicate");
    } catch (LogicException $e) {
        echo "duplicate\n";
    }
    var_dump($a->isCompleted(), $b->isCompleted());
    $latch->done(7, false);
    await $a, $b;
    var_dump($a, $a === $b, $b === $latch->wait());
    try {
        $latch->done(8, 42);
    } catch (LogicException $e) {
        echo "complete\n";
    }
}
?>
--EXPECT--
invalid count
array(0) {
}
duplicate
bool(false)
bool(false)
array(2) {
  ["item"]=>
  NULL
  [7]=>
  bool(false)
}
bool(true)
bool(true)
complete
