--TEST--
Native class: std container subscript elements pass as typed Native arguments
--FILE--
<?php

#[Native]
final class SubscriptNativeArgItem
{
    public int $value = 1;

    public function __construct(int $value)
    {
        $this->value = $value;
    }

    public function doubled(): int
    {
        return $this->value * 2;
    }
}

function readItem(SubscriptNativeArgItem $item): int
{
    return $item->value;
}

function readDoubled(SubscriptNativeArgItem $item): int
{
    return $item->doubled();
}

function main(): void
{
    $vector = std::vector<SubscriptNativeArgItem>();
    $vector[] = new SubscriptNativeArgItem(3);
    echo readItem($vector[0]), ',', readDoubled($vector[0]), "\n";

    $map = std::map<string, SubscriptNativeArgItem>();
    $map['a'] = new SubscriptNativeArgItem(5);
    echo readItem($map['a']), "\n";

    $ordered = std::orderedMap<int, SubscriptNativeArgItem>();
    $ordered[7] = new SubscriptNativeArgItem(9);
    echo readItem($ordered[7]), "\n";

    $fixed = std::array<SubscriptNativeArgItem, 2>();
    $fixed[1] = new SubscriptNativeArgItem(11);
    echo readItem($fixed[1]), "\n";

    for ($i = 0; $i < 50000; $i++) {
        $temporary = new SubscriptNativeArgItem($i);
    }
    echo readItem($vector[0]), "\n";
}
?>
--EXPECT--
3,6
5
9
11
3
