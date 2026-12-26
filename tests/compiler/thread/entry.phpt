--TEST--
AOT thread entries separate physical captures, defaults and variadic user arguments
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Std\Thread;
use Std\Thread\Queue;

function asSwooleQueue(Queue $queue): Swoole\Thread\Queue
{
    return $queue;
}

function asStdThread(Swoole\Thread $thread): Thread
{
    return $thread;
}

function main(): void
{
    $q = asSwooleQueue(new Queue());
    $prefix = 'job-';
    $numbers = [20, 22];
    $t = std::thread(
        static function (Queue $out, int $id, int ...$values) use ($prefix): int {
            $out->push($prefix . $id, Queue::NOTIFY_ONE);
            return array_sum($values);
        },
        $q, 7, ...$numbers
    );
    var_dump(asStdThread($t) === $t, $t instanceof Thread, $t instanceof Swoole\Thread, $q instanceof Swoole\Thread\Queue);
    var_dump($t->join(), $t->join(), $t->getExitStatus(), $t->getResult(), $q->pop(1.0));
    $base = 40;
    $a = std::thread(static fn(int $x = 2) => $x + $base);
    $a->join();
    var_dump($a->getResult());
    $b = std::thread(function () use ($base): array {
        return [func_num_args(), count(func_get_args()), func_get_arg(1), count(Thread::getArguments()), $base];
    }, null, 'hello');
    $b->join();
    var_dump($b->getResult() === [2, 2, 'hello', 3, 40]);
    $c = std::thread(function () {});
    var_dump($c->join(), $c->getExitStatus(), Thread::activeCount());
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
int(0)
int(42)
string(5) "job-7"
int(42)
bool(true)
bool(true)
int(0)
int(1)
