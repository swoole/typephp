--TEST--
Native container selections evaluate only the chosen arm and publish a complete result
--FILE--
<?php
#[Native]
class Item {
    public function __construct(public int $id) {}
}

function mark(int $id): int {
    echo "mark ", $id, "\n";
    if ($id < 0) { throw new RuntimeException('invalid'); }
    return $id;
}

#[Native]
function rows(int $id): std::vector<Item> {
    return std::vector<Item>([new Item($id)]);
}

function readFirst(std::vector<Item> $items): int {
    return $items[0]->id;
}

#[Native]
function choose(int $id): std::vector<Item> {
    try {
        return match (mark($id)) {
            1, 2 => rows(mark(11)),
            3 => $id > 0 ? std::vector<Item>([new Item(mark(33))]) : rows(mark(-1)),
            default => throw new RuntimeException('bad choice'),
        };
    } finally {
        echo "finally\n";
    }
}

function test(bool $flag): void {
    $items = $flag ? rows(mark(1)) : rows(mark(2));
    echo $items[0]->id, "\n";
    $items = match ($flag) {
        true => $items->copy(),
        false => std::vector<Item>([$items[0], new Item(mark(3))]),
    };
    echo count($items), ' ', $items[0]->id, "\n";
    try {
        $items = $flag ? rows(mark(-1)) : throw new RuntimeException('stopped');
    } catch (RuntimeException $e) {
        echo $e->getMessage(), ' ', $items[0]->id, "\n";
    }
    unset($items);
    try {
        $items = match ($flag) { true => choose(1) };
    } catch (UnhandledMatchError $e) {
        var_dump(isset($items));
    }
    if (isset($items)) { echo $items[0]->id, "\n"; }
    echo readFirst($flag ? choose(3) : rows(mark(4))), "\n";
}

function main(): void {
    test(true);
    test(false);
    for ($i = 0; $i < 2; $i++) {
        $v = $i < 2 ? std::vector<Item>(2) : rows(mark(-1));
        echo count($v), "\n";
    }
    $a = match ($i) {
        2 => std::array<Item, 2>([new Item(7), new Item(8)]),
        default => std::array<Item, 2>(),
    };
    $m = $i === 2 ? std::map<string, Item>(['x' => $a[1]]) : std::map<string, Item>();
    echo $m['x']->id, "\n";
    $src = rows(9);
    unset($v);
    $v = $src->copy();
    $v[0]->id = 10;
    $v->clear();
    echo count($src), ' ', $src[0]->id, "\n";
}
?>
--EXPECT--
mark 1
1
1 1
mark -1
invalid 1
mark 1
mark 11
finally
11
mark 3
mark 33
finally
33
mark 2
2
mark 3
2 2
stopped 2
bool(false)
mark 4
4
2
2
8
1 10
