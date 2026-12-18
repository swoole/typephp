--TEST--
Async blocks copy reference-backed values and Std containers and can share channels and Promises
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
function launch(std::vector<int> $values): mixed
{
    $task = async {
        $values[0] = 42;
        return $values[0];
    };
    return $task;
}

function main(): void
{
    $values = std::vector<int>([10, 20]);
    $a = async {
        $values[1]++;
        return $values[1];
    };
    $b = launch($values);
    await $a, $b;
    var_dump($a, $b, $values[0], $values[1]);

    $n = std::any(12);
    $increment = function () use (&$n) { $n++; };
    $task = async {
        $change = function () use (&$n) { $n++; };
        $change();
        return $n;
    };
    await $task;
    var_dump($task, $n);
    $increment();
    var_dump($n);

    $channel = std::chan(1);
    $first = async { return $channel->pull(); };
    $second = async {
        await $first;
        return $first + 1;
    };
    async { $channel->push(4); }
    await $second, $first;
    var_dump($second, $first);
}
?>
--EXPECT--
int(21)
int(42)
int(10)
int(20)
int(13)
int(12)
int(13)
int(5)
int(4)
