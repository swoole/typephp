--TEST--
Promise and Latch waits time out independently, discard stale waiters and preserve results
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Std\TimeoutException;

function checkWait(object $target): void
{
    foreach ([0.0, 0.005] as $timeout) {
        try {
            $target->wait($timeout);
        } catch (TimeoutException $e) {
            echo "timeout\n";
        }
    }
    $waiters = new ReflectionProperty($target, 'waiters');
    var_dump(count($waiters->getValue($target)));
}

function main(): void
{
    $gate = std::latch(2);
    $gate->done('first', 42);
    $task = async {
        $data = $gate->wait();
        return $data['answer'];
    };
    $copy = async {
        return $task->wait();
    };
    checkWait($task);
    checkWait($gate);
    var_dump($task->isCompleted());
    $gate->done('answer', false);
    var_dump($gate->wait(0), $task->wait(1.0), $task->wait(0.0));
    await $task, $copy;
    var_dump($task, $copy);

    $empty = async {};
    var_dump($empty->wait(), $empty->wait(-1));
    foreach ([-2.0, -0.1, INF, NAN] as $invalid) {
        try {
            $empty->wait($invalid);
        } catch (ValueError $e) {
            echo "invalid\n";
        }
    }
    try {
        $gate->wait(-2.0);
    } catch (ValueError $e) {
        echo "invalid latch\n";
    }
}
?>
--EXPECT--
timeout
timeout
int(1)
timeout
timeout
int(1)
bool(false)
array(2) {
  ["first"]=>
  int(42)
  ["answer"]=>
  bool(false)
}
bool(false)
bool(false)
bool(false)
bool(false)
NULL
NULL
invalid
invalid
invalid
invalid
invalid latch
