--TEST--
Promise cancellation interrupts hooked sleep, runs cleanup, and notifies every waiter
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Std\CanceledException;

function observe(mixed $task): string
{
    await $task;
    return $task;
}

function main(): void
{
    $task = async {
        try {
            sleep(5);
            echo "sleep returned\n";
        } catch (CanceledException $e) {
            echo "interrupted\n";
            return 'fallback';
        } finally {
            echo "cleanup\n";
        }
    };
    $first = async observe($task);
    $second = async observe($task);
    $accepted = $task->cancel();
    $repeated = $task->cancel();
    // The driver may finish the I/O cancellation on a later reactor tick.
    await $first, $second;
    var_dump($accepted, $repeated);
    var_dump($first, $second, $task->isCompleted());
    var_dump($task->wait(0.0));

    // Only the task may finish its own cleanup. A second cancellation
    // must not interrupt the finally block or release its waiters early.
    $cleanup = std::latch(1);
    $blocked = std::latch(1);
    $other = async {
        try {
            $blocked->wait();
        } catch (CanceledException $e) {
            return 'handled';
        } finally {
            $cleanup->wait();
        }
    };
    var_dump($other->cancel(), $other->isCompleted(), $other->cancel());
    $cleanup->done('ready', true);
    echo observe($other), "\n";

    $ready = async strlen("abc");
    var_dump($ready->cancel(), $ready->wait());
}
?>
--EXPECT--
interrupted
cleanup
bool(true)
bool(false)
string(8) "fallback"
string(8) "fallback"
bool(true)
string(8) "fallback"
bool(true)
bool(false)
bool(false)
handled
bool(false)
int(3)
