--TEST--
Integer reductions commit only the last foreach bindings and replay failed probes from the start
--FILE--
<?php
declare(strict_types=1);

class PriceItem
{
    public int $price = 1;
}
class DiscountItem extends PriceItem {}

function sumObjects(array $items, PriceItem $item): void
{
    $total = 5;
    foreach ($items as $item) {
        $total += $item->price;
    }
    echo $total, '/', $item->price, "\n";
}

function sumMap(array $map): void
{
    $total = 3;
    foreach ($map as $key => $value) {
        $total += $value;
    }
    echo $total, '/', $key, '/', $value, "\n";
}

function main(): void
{
    $a = new PriceItem();
    $b = new PriceItem();
    $b->price = 4;
    $c = new DiscountItem();
    $c->price = 9;
    sumObjects([], $a);
    sumObjects([$a, $b], $a);
    sumObjects([$a, $b, $c], $b);
    $alias =& $b->price;
    $alias = 12;
    sumObjects([$a, $b], $a);
    sumMap(['a' => 1, 'b' => 2, 'last' => 3]);
    sumMap(['a' => 1, -7 => 2]);
    sumMap(['a' => 1, 'b' => '2', 'last' => 3]);
    $rows = ['a' => 1, 'b' => 2, 'c' => 3];
    unset($rows['b']);
    sumMap($rows);
}
?>
--EXPECT--
5/1
10/4
19/9
18/12
9/last/3
6/-7/2
9/last/3
7/c/3
