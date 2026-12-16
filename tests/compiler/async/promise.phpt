--TEST--
Async captures operands in order and await replaces only the specified variables
--SKIPIF--
<?php if (!extension_loaded("swoole")) die("skip requires Swoole"); ?>
--FILE--
<?php
function nextNumber(int $value): int
{
    return $value + 1;
}

class Worker
{
    public function twice(int $value): int
    {
        return $value * 2;
    }
}

function main(): void
{
    $worker = new Worker();
    $method = 'twice';
    $i = 3;
    $direct = nextNumber($i);
    $a = async nextNumber($i++);
    $b = async $worker->{$method}($i++);
    $c = async (function (int $x) { return $x * 3; })($i++);
    $copy = $a;
    var_dump($direct, $i, is_object($a));
    await $a, $b, $c;
    var_dump($a, $b, $c, $copy->isCompleted());
    await $copy;
    var_dump($copy);
}
?>
--EXPECT--
int(4)
int(6)
bool(true)
int(4)
int(8)
int(15)
bool(true)
int(4)
