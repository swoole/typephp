--TEST--
Inline algorithms capture Native objects by value and keep object identities, roots and null checks
--FILE--
<?php
#[Native]
class Item {
    public int $id;
    public function __construct(int $id) { $this->id = $id; }
}
#[Native]
function selectItems(std::vector<Item> $items, Item $selected): std::vector<Item> {
    return $items->slice(0)->filter(fn(Item $item): bool => $item === $selected);
}
function main(): void {
    $a = new Item(4);
    $b = new Item(4);
    $items = std::vector<Item>();
    $items->push($a);
    $items->push($b);
    $only = selectItems($items, $b);
    var_dump($only->count(), $only->first() === $b);
    $items->reverse();
    $items->sort(fn(Item $l, Item $r): int => $l->id <=> $r->id);
    var_dump($items->first() === $b);
    $ids = std::vector<uint16>([1, 2, 3]);
    $objects = $ids->map(function(uint16 $i) use ($a): Item {
        $a->id += $i;
        return $a;
    });
    var_dump($a->id, $objects[0] === $objects[2], $objects[2] === $a);
    $bytes = $objects->map(fn(Item $item): uint8 => $item->id * 30);
    var_dump($bytes->last());
    $sum = $objects->reduce(fn(int $sum, Item $i): int => $sum + $i->id, 100);
    var_dump($sum);
    $last = $ids->reduce(fn(Item $acc, int $i): Item => new Item($acc->id + $i), $a);
    var_dump($last->id, $a->id);
    $offset = $ids->map(fn($n) => $n + $b->id);
    var_dump($offset->last());
    $other = $ids->map(function(int $n) use ($b): Item {
        if ($n === 2) {
            $b = new Item(99);
        }
        return $b;
    });
    var_dump($other->first() === $b, $other[1]->id, $other->last() === $b, $b->id);
    $slots = std::array<Item, 1>();
    try { $slots->map(fn(Item $unused): int => 1)->count(); }
    catch (Error $e) { echo "null\n"; }
}
?>
--EXPECT--
int(1)
bool(true)
bool(true)
int(10)
bool(true)
bool(true)
int(44)
int(130)
int(16)
int(10)
int(7)
bool(true)
int(99)
bool(true)
int(4)
null
