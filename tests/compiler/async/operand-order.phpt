--TEST--
Async snapshots the receiver, dynamic name and arguments in source order
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
class Worker
{
    public int $value = 2;
    public function read(Worker $other): int { return $this->value; }
    public function first(string $name): int { return 1; }
    public function second(string $name): int { return 2; }
}

function combine(int $x, int $y): int
{
    return 10 * $x + $y;
}

function main(): void
{
    $worker = new Worker();
    $worker->value = 1;
    $a = async $worker->read($worker = new Worker());
    $method = 'first';
    $b = async $worker->{$method}($method = 'second');
    $x = 3;
    $c = async combine($x, ++$x);
    $x = 3;
    $d = async combine(y: $x, x: ++$x);
    $args = [2, 3];
    $e = async combine(...$args);
    $f = async { return combine(...$args); };
    await $a, $b, $c, $d, $e, $f;
    var_dump($a, $b, $c, $d, $e, $f, $method, $worker->value);
}
?>
--EXPECT--
int(1)
int(1)
int(34)
int(43)
int(23)
int(23)
string(6) "second"
int(2)
