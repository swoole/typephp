--TEST--
A suspended task keeps its operands and wakes multiple waiting coroutines
--SKIPIF--
<?php if (!extension_loaded('swoole')) die('skip requires Swoole'); ?>
--FILE--
<?php
use Swoole\Coroutine;

function pausedValue(object $state, int $n): int
{
    $state->id = Coroutine::getCid();
    Coroutine::yield();
    return $n;
}

function readValue(mixed $promise): mixed
{
    await $promise;
    return $promise;
}

function main(): void
{
    $state = new stdClass();
    $input = 17;
    $p = async pausedValue($state, $input++);
    $first = async readValue($p);
    $second = async readValue($p);
    var_dump($p->isCompleted(), $first->isCompleted(), $second->isCompleted(), $input);
    Coroutine::resume($state->id);
    await $p, $first, $second;
    var_dump($p, $first, $second);
}
?>
--EXPECT--
bool(false)
bool(false)
bool(false)
int(18)
int(17)
int(17)
int(17)
