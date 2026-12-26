--TEST--
Typed algorithm callbacks keep PHP object identity, class return types and captured values
--FILE--
<?php
final class Item {
    public int $id;
    public function __construct(int $id) { $this->id = $id; }
}
function items(std::vector<int> $ids): std::vector<Item> {
    return $ids->map(fn(int $i): Item => new Item($i));
}
function main(): void {
    $numbers = std::vector<int>([3, 1, 2, 1]);
    $v = items($numbers);
    $earlier = $v[1];
    $later = $v[3];
    $v->sort(fn(Item $a, Item $b): int => $a->id <=> $b->id);
    var_dump($v->first() === $earlier, $v[1] === $later, $v->last()->id);
    $limit = 2;
    $kept = $v->filter(fn(Item $i): bool => $i->id < $limit);
    $v->clear();
    var_dump($kept->first() === $earlier, $kept->count());
    $acc = $kept->reduce(fn(Item $previous, Item $item): Item => $item, $earlier);
    var_dump($acc === $later);
    $result = $numbers->map(fn(int $n): float => $n + 0.5);
    var_dump($result->first());
    $values = std::array<int, 3>([2, 3, 1]);
    $values->sort(fn(int $a, int $b): int => $b <=> $a);
    var_dump($values->first(), $values->last());
}
?>
--EXPECT--
bool(true)
bool(true)
int(3)
bool(true)
int(2)
bool(true)
float(3.5)
int(3)
int(1)
