--TEST--
Native std container parameters with extra arguments and nullable Native return
--FILE--
<?php

#[Native]
final class MultiParamItem
{
    public int $value = 1;

    public function __construct(int $value)
    {
        $this->value = $value;
    }
}

function fillVector(std::vector<MultiParamItem> $items, int $value): void
{
    $items[] = new MultiParamItem($value);
}

function pickVector(std::vector<MultiParamItem> $items, array $payload): ?MultiParamItem
{
    return count($items) > 0 ? $items[0] : null;
}

function fillMap(std::map<string, MultiParamItem> $items, string $key, int $value): void
{
    $items[$key] = new MultiParamItem($value);
}

function pickMap(std::map<string, MultiParamItem> $items, array $payload): ?MultiParamItem
{
    return isset($items['one']) ? $items['one'] : null;
}

function fillOrdered(std::orderedMap<int, MultiParamItem> $items, int $key, int $value): void
{
    $items[$key] = new MultiParamItem($value);
}

function pickOrdered(std::orderedMap<int, MultiParamItem> $items, array $payload): ?MultiParamItem
{
    return isset($items[10]) ? $items[10] : null;
}

function fillFixed(std::array<MultiParamItem, 2> $items, int $value): void
{
    $items[0] = new MultiParamItem($value);
}

function pickFixed(std::array<MultiParamItem, 2> $items, array $payload): ?MultiParamItem
{
    return isset($items[0]) ? $items[0] : null;
}

function main(): void
{
    $vector = std::vector<MultiParamItem>();
    fillVector($vector, 3);
    $pickedVector = pickVector($vector, []);
    echo $pickedVector->value, "\n";

    $map = std::map<string, MultiParamItem>();
    fillMap($map, 'one', 5);
    $pickedMap = pickMap($map, []);
    echo $pickedMap->value, "\n";

    $ordered = std::orderedMap<int, MultiParamItem>();
    fillOrdered($ordered, 10, 7);
    $pickedOrdered = pickOrdered($ordered, []);
    echo $pickedOrdered->value, "\n";

    $fixed = std::array<MultiParamItem, 2>();
    fillFixed($fixed, 9);
    $pickedFixed = pickFixed($fixed, []);
    echo $pickedFixed->value, "\n";
}
?>
--EXPECT--
3
5
7
9
