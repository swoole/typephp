--TEST--
Bounded integer magnitudes, lengths and counts preserve results and evaluation order
--FILE--
<?php
declare(strict_types=1);

function bounded(int $x): void
{
    var_dump(max(0, min(100, abs($x))), min(abs($x), 100));
}

function lengths(string $text, array $items, int $limit): void
{
    var_dump(min(count($items), strlen($text)), min(count($items), max(1, $limit)));
    var_dump(min(strlen($text), $limit), max($limit, count($items)));
}

function main(): void
{
    bounded(PHP_INT_MIN);
    bounded(-7);
    bounded(0);
    bounded(PHP_INT_MAX);
    lengths("x\0y", [1, 2, 3, 4], -5);
    lengths('', [1], 3);
    $x = -3;
    var_dump(min(100, abs($x++)), $x);
    var_dump(min(1.5, abs(-2.0)));
    $sum = 0;
    for ($i = 0; $i < 150000; ++$i) {
        $value = ($i & 255) - 128;
        $sum += max(0, min(100, abs($value)));
    }
    var_dump($sum);
}
?>
--EXPECT--
int(100)
int(100)
int(7)
int(7)
int(0)
int(0)
int(100)
int(100)
int(3)
int(1)
int(-5)
int(4)
int(0)
int(1)
int(0)
int(3)
int(3)
int(-2)
float(1.5)
int(9140000)
