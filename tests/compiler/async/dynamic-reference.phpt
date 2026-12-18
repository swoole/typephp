--TEST--
Dynamic async targets reject reference arguments before launch without calling the target
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
class Worker
{
    public function change(int &$x): int { echo "called\n"; return ++$x; }
    public static function bump(int &$x): int { echo "called\n"; return ++$x; }
    public function read(int $x): int { return $x; }
}

function run(mixed $fn, int $x): void
{
    try {
        $p = async $fn($x);
        await $p;
        var_dump($p);
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
}

function main(): void
{
    $obj = new Worker();
    $x = 10;
    $name = 'change';
    try {
        async $obj->{$name}($x);
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    $name = 'bump';
    try {
        async Worker::{$name}($x);
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    run(function (int &$v): int { return ++$v; }, $x);
    run(fn(int $v): int => $v + 1, $x);
    $name = 'read';
    $result = async $obj->{$name}($x);
    await $result;
    var_dump($result, $x);
}
?>
--EXPECT--
async does not support reference arguments
async does not support reference arguments
async does not support reference arguments
int(11)
int(10)
int(10)
