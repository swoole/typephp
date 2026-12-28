--TEST--
Typed foreach binds each object before the body and coalescing checks each receiver afresh
--FILE--
<?php
class LoopItem
{
    public int $value = 0;
    public function read(): int { return $this->value; }
}
class ExtendedLoopItem extends LoopItem
{
    public int $other = 9;
}
function fallbackNumber(): int
{
    echo 'missing|';
    return 7;
}
function readObjects(array $items, LoopItem $item): void
{
    foreach ($items as $item) {
        echo $item->read(), '/', ($item->value ?? fallbackNumber()), '/', ($item?->value ?? fallbackNumber()), '|';
        $items[1] = new LoopItem();
    }
    echo $item->value, "\n";
}
function nullableRead(?LoopItem $item): void
{
    $sum = 0;
    for ($i = 0; $i < 2; ++$i) {
        $sum += $item?->value ?? fallbackNumber();
        $item = null;
    }
    echo $sum, "\n";
}
function main(): void
{
    $first = new LoopItem();
    $second = new LoopItem();
    $second->value = 4;
    $third = new ExtendedLoopItem();
    $third->value = 6;
    readObjects([$first, $second, $third, $first], $first);
    readObjects([], $second);
    nullableRead($second);
}
?>
--EXPECT--
0/0/0|4/4/4|6/6/6|0/0/0|0
4
missing|11
