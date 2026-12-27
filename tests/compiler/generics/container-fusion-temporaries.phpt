--TEST--
Adjacent single-use Std temporaries preserve conversions, Native identity, slot checks and evaluation order
--FILE--
<?php
#[Native]
class Item {
    public uint8 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

function pages(std::vector<uint8> $v, int $offset, int $length): int {
    $bytes = $v->map(fn(uint8 $x): uint8 => $x * 10);
    $large = $bytes->filter(fn(uint8 $x): bool => $x > 200);
    $page = $large->slice($offset, $length);
    return $page->reduce(fn(int $s, uint8 $x): int => $s + $x, 0);
}

#[Native]
function selectItems(std::vector<Item> $rows, Item $skip): std::vector<Item> {
    $matches = $rows->filter(fn(Item $r): bool => $r !== $skip);
    return $matches->slice(-2);
}

function clearForSeed(std::vector<int> $v): int {
    $v->clear();
    return 10;
}

function traceMap(int $x): int {
    echo "map ", $x, "\n";
    return $x;
}

function main(): void {
    $prices = std::vector<int>([10, 20, 30, 40]);
    $selected = $prices->filter(fn(int $n): bool => $n >= 30);
    $discounted = $selected->map(fn(int $n): int => $n - 5);
    $total = $discounted->reduce(fn(int $sum, int $n): int => $sum + $n, 0);
    var_dump($total);

    $v = std::vector<uint8>([1, 100, 200, 0]);
    var_dump(pages($v, 0, 3), pages($v, -1, 1), pages($v, 1, -1));
    $a = std::array<int, 3>([0, 1, 2]);
    $rounded = $a->map(fn(int $x): float32 => 16777216.0 + $x);
    $n = count($rounded->filter(fn(float32 $x): bool => $x === 16777216.0));
    var_dump($n);

    $tree = std::orderedMap<uint16, int>();
    $tree[2] = 2;
    $tree[1] = 8;
    $tree[3] = 4;
    $values = $tree->values();
    $largeValues = $values->filter(fn(int $x): bool => $x > 2);
    $last = $largeValues[1];
    var_dump($last);
    $sum = 0;
    $keys = $tree->keys();
    foreach ($keys as $k) {
        $sum += $k;
    }
    var_dump($sum);

    $a1 = new Item(1);
    $b = new Item(2);
    $rows = std::vector<Item>();
    $rows->push($a1);
    $rows->push($b);
    $rows->push($a1);
    $result = selectItems($rows, $b);
    var_dump($result[0] === $a1, $result[1] === $a1);
    $hits = $rows->filter(fn(Item $r): bool => $r->id > 1);
    $hit = $hits->first();
    $hit->id = 7;
    var_dump($b->id);
    $slots = std::array<Item, 2>();
    $slots[0] = $a1;
    try {
        checkSlots($slots);
    } catch (Error $e) {
        echo "checked tail\n";
    }

    $saved = $rows->filter(fn(Item $r): bool => $r->id < 5);
    $a1->id = 9;
    var_dump($saved->count(), $saved->first()->id);
    $changed = $rows->map(fn(Item $r): int => ++$r->id);
    $first = $changed->first();
    var_dump($first, $a1->id, $b->id);

    $numbers = std::vector<int>([1, 2, 3]);
    $traced = $numbers->map(fn(int $x): int => traceMap($x));
    $one = $traced->first();
    var_dump($one);
    $positive = $numbers->filter(fn(int $n): bool => $n > 0);
    $sum2 = $positive->reduce(fn(int $s, int $n): int => $s + $n, clearForSeed($numbers));
    var_dump($sum2, $numbers->count());
}

function checkSlots(std::array<Item, 2> $slots): void {
    $mapped = $slots->map(fn(Item $r): int => $r->id);
    $one = $mapped->first();
    var_dump($one);
}
?>
--EXPECT--
int(60)
int(440)
int(208)
int(0)
int(2)
int(4)
int(6)
bool(true)
bool(true)
int(7)
checked tail
int(2)
int(9)
int(10)
int(11)
int(8)
map 1
map 2
map 3
int(1)
int(16)
int(0)
