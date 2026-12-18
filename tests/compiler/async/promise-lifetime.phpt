--TEST--
Pending Promises cannot be detached or await themselves and cancelled waiters release their channels
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Swoole\Coroutine;

function main(): void
{
    $gate = std::chan(1);
    $task = async {
        $self = $gate->pull();
        try {
            await $self;
        } catch (LogicException $e) {
            return $e->getMessage();
        }
        return 'unexpected';
    };
    try {
        $copy = clone $task;
    } catch (Error $e) {
        echo "clone rejected\n";
    }
    try {
        serialize($task);
    } catch (LogicException $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        unserialize('O:21:"TypePhp\\Async\\Promise":0:{}');
    } catch (LogicException $e) {
        echo $e->getMessage(), "\n";
    }

    $state = new stdClass();
    $waiting = async {
        $state->id = Coroutine::getCid();
        try {
            await $task;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        return 'unexpected';
    };
    $other = async {
        await $task;
        return $task;
    };
    $waiters = new ReflectionProperty($task, 'waiters');
    var_dump(count($waiters->getValue($task)));
    Coroutine::cancel($state->id);
    await $waiting;
    echo $waiting, "\n";
    var_dump(count($waiters->getValue($task)));
    $gate->push($task);
    await $task, $other;
    echo $task, "\n", $other, "\n";
}
?>
--EXPECT--
clone rejected
Cannot serialize a Promise
Cannot unserialize a Promise
int(2)
Async wait interrupted
int(1)
An async task cannot await itself
An async task cannot await itself
