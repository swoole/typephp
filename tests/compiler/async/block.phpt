--TEST--
Async blocks run in a fresh function scope with by-value captures and a nullable result
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Swoole\Coroutine;

function launch(int &$value, array $items, object $state): mixed
{
    $task = async {
        $state->id = Coroutine::getCid();
        Coroutine::yield();
        $value++;
        $items[] = $value;
        return $items;
    };
    $items[] = 99;
    return $task;
}

class Worker
{
    public int $base = 7;

    public function start(int $offset): mixed
    {
        $task = async {
            $inner = async {
                return $this->base + $offset;
            };
            await $inner;
            return $inner;
        };
        return $task;
    }
}

function main(): void
{
    $state = new stdClass();
    $number = 10;
    $items = [1];
    $task = launch($number, $items, $state);
    $number = 20;
    Coroutine::resume($state->id);
    await $task;
    var_dump($task, $number, $items);

    $local = 'outside';
    $base = 5;
    $other = 3;
    $result = async {
        $local = 2;
        $base = $base + $local;
        $arrow = fn(int $local): int => $local + $base;
        $closure = function () use ($other): int { return $other; };
        return $arrow($closure());
    };
    await $result;
    var_dump($result, $local, $base);

    $worker = new Worker();
    $result = $worker->start(4);
    await $result;
    var_dump($result);

    async { $state->done = true; }
    $empty = async {};
    $implicit = async { $base++; };
    $explicit = async { return; };
    await $empty, $implicit, $explicit;
    var_dump($state->done, $empty, $implicit, $explicit, $base);
}
?>
--EXPECT--
array(2) {
  [0]=>
  int(1)
  [1]=>
  int(11)
}
int(20)
array(1) {
  [0]=>
  int(1)
}
int(10)
string(7) "outside"
int(5)
int(11)
bool(true)
NULL
NULL
NULL
int(5)
