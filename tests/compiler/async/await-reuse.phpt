--TEST--
Async bindings can be reused and Promise copies can cross dynamic storage
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
class Holder
{
    public mixed $result = null;
}

function fetch(int $n): int
{
    return $n;
}

function makeTask(int $value): mixed
{
    $task = async fetch($value);
    return $task;
}

function resolve(mixed $task): mixed
{
    await $task;
    return $task;
}

function main(): void
{
    $holder = new Holder();
    $task = async fetch(10);
    $holder->result = $task;
    $data = ['result' => $task];
    $task = async fetch(20);
    await $task;
    var_dump($task);
    $task = 30;
    var_dump($task);

    $task = $holder->result;
    $copy = $data['result'];
    await $task, $copy;
    var_dump($task, $copy, is_object($holder->result), is_object($data['result']));

    for ($i = 0; $i < 2; $i++) {
        if ($i === 0) {
            $task = async fetch(40);
        } else {
            $task = async fetch(50);
        }
        await $task;
        var_dump($task);
    }
    $fromCall = makeTask(55);
    await $fromCall;
    var_dump($fromCall);

    $a = $b = async fetch(60);
    var_dump(resolve($a), is_object($a));
    await $a, $b;
    var_dump($a, $b);
    try {
        await $a;
    } catch (TypeError $error) {
        echo $error->getMessage(), "\n";
    }
    try {
        resolve(123);
    } catch (TypeError $error) {
        echo $error->getMessage(), "\n";
    }
}
?>
--EXPECT--
int(20)
int(30)
int(10)
int(10)
bool(true)
bool(true)
int(40)
int(50)
int(55)
int(60)
bool(true)
int(60)
int(60)
await expects a TypePHP Promise
await expects a TypePHP Promise
