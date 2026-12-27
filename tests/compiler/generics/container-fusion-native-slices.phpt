--TEST--
Native filtered slices preserve match positions, slot checks, object roots and evaluation order
--FILE--
<?php
#[Native]
class Row {
    public uint8 $id;
    public float32 $score;
    public function __construct(int $id) {
        $this->id = $id;
        $this->score = 16777216.0;
    }
    public function touch(): int {
        return ++$this->id;
    }
}

#[Native]
function selectRows(std::vector<Row> $rows, Row $skip, int $offset, int $size): std::vector<Row> {
    return $rows->filter(fn(Row $r): bool => $r !== $skip)
                ->slice($offset, $size)->map(fn(Row $r): Row => $r);
}

#[Native]
function makeRows(): std::vector<Row> {
    $v = std::vector<Row>();
    $v->push(new Row(7));
    $v->push(new Row(8));
    $v->push(new Row(9));
    return $v;
}

#[Native]
function clearForOffset(std::vector<Row> $v): int {
    $v->clear();
    return 1;
}

function checkPage(std::vector<Row> $v, Row $skip, int $offset, int $size): void {
    $all = $v->filter(fn(Row $r): bool => $r !== $skip);
    $expected = $all->slice($offset, $size);
    $actual = selectRows($v, $skip, $offset, $size);
    $count = $v->filter(fn(Row $r): bool => $r !== $skip)->slice($offset, $size)->count();
    if ($actual->count() !== $expected->count() || $count !== $expected->count()) {
        throw new RuntimeException('Wrong page size');
    }
    for ($i = 0; $i < $count; ++$i) {
        if ($expected[$i] !== $actual[$i]) {
            throw new RuntimeException('Wrong object or order');
        }
    }
}

function main(): void {
    $a = new Row(100);
    $b = new Row(200);
    $c = new Row(101);
    $d = new Row(100);
    $v = std::vector<Row>();
    $v->push($b);
    $v->push($a);
    $v->push($c);
    $v->push($d);
    $v->push($a);
    for ($i = -6; $i <= 6; ++$i) {
        for ($n = -6; $n <= 6; ++$n) {
            checkPage($v, $b, $i, $n);
        }
    }
    echo "pages ok\n";
    $page = $v->filter(fn(Row $r): bool => $r->id < 150)->slice(-3, -1);
    var_dump($page->first() === $c, $page->last() === $d);
    $factor = 10;
    $ids = $v->filter(fn(Row $r): bool => $r !== $b)->slice(1, 2)
             ->map(fn(Row $r): uint8 => $r->id * $factor);
    var_dump($ids->first(), $ids->last());
    $total = $v->filter(fn(Row $r): bool => $r !== $b)->slice(-3, -1)
               ->map(fn(Row $r): uint8 => $r->id * $factor)
               ->reduce(fn(int $s, uint8 $x): int => $s + $x, 0);
    var_dump($total);
    var_dump($v->map(fn(Row $r): float32 => $r->score + 1.0)
               ->filter(fn(float32 $x): bool => $x === 16777216.0)->slice(-2)->count());
    var_dump($v->map(fn(Row $r): uint8 => $r->id * 10)->slice(1, 2)[1]);
    var_dump($v->filter(fn(Row $r): bool => $r !== $b)->slice(0, 3)
               ->filter(fn(Row $r): bool => $r->id === 100)->slice(-1)[0] === $d);
    var_dump($v->filter(fn(Row $r): bool => true)->slice(1, 2)->getOrDefault(2, $d) === $d);
    var_dump($v->filter(fn(Row $r): bool => true)->slice(1, 2)->keyExists(2));
    var_dump($v->filter(fn(Row $r): bool => $r !== $b)->slice(-3, 2)->indexOf($d));
    var_dump($v->filter(fn(Row $r): bool => $r !== $b)->slice(-3, 2)->contains($a));
    var_dump($v->filter(fn(Row $r): bool => true)->slice(-2)->last() === $a);
    var_dump($v->filter(fn(Row $r): bool => false)->slice(-1)->isEmpty());
    try {
        $bad = $v->filter(fn(Row $r): bool => $r !== $b)->slice(-3, 2)[2];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }

    $tree = std::orderedMap<uint16, Row>();
    $tree[10] = $c;
    $tree[20] = $b;
    $tree[30] = $a;
    $tree[40] = $d;
    var_dump($tree->filter(fn(Row $r): bool => $r !== $b)->keys()->slice(-2)->first());
    $objects = $tree->values()->filter(fn(Row $r): bool => $r !== $b)->slice(-2);
    var_dump($objects[0] === $a, $objects[1] === $d);
    $m = std::map<string, Row>();
    $m['a'] = $a;
    $m['b'] = $b;
    $m['c'] = $c;
    $matched = $m->values()->filter(fn(Row $r): bool => $r !== $b);
    var_dump($m->values()->filter(fn(Row $r): bool => $r !== $b)->slice(-1)->first() === $matched->last());

    $slots = std::array<Row, 4>();
    $slots[1] = $a;
    $slots[2] = $b;
    var_dump($slots->slice(1, 2)->filter(fn(Row $r): bool => true)->slice(-1)->first() === $b);
    $slots[0] = $c;
    try {
        $slots->filter(fn(Row $r): bool => true)->slice(0, 1)->count();
    } catch (Error $e) { echo "checked past end\n"; }
    try {
        $slots->map(fn(Row $r): int => $r->id)->slice(0, 0)->count();
    } catch (Error $e) { echo "checked empty window\n"; }
    $slots[3] = $d;
    $slots[0] = null;
    try {
        $slots->filter(fn(Row $r): bool => true)->slice(-1)->last();
    } catch (Error $e) { echo "checked before tail\n"; }
    $slots[0] = $c;
    var_dump($slots->filter(fn(Row $r): bool => $r->id < 150)->slice(-2)
                   ->reduce(fn(int $s, Row $r): int => $s + $r->id, 0));

    $saved = makeRows()->filter(fn(Row $r): bool => $r !== $b)->slice(-2);
    $seen = $v->map(fn(Row $r): int => $r->touch())->slice(0, 1)->first();
    var_dump($seen, $a->id, $c->id);
    $hit = $v->filter(fn(Row $r): bool => true)->slice(clearForOffset($v), 1)->first();
    var_dump($hit === $a, $v->isEmpty());
    $page[1]->id = 44;
    var_dump($d->id, $a->id);
    for ($i = 0; $i < 100000; ++$i) {
        $discard = new Row($i);
    }
    var_dump($saved[0]->id, $saved[1]->id);
}
?>
--EXPECT--
pages ok
bool(true)
bool(true)
int(242)
int(232)
int(474)
int(2)
int(242)
bool(true)
bool(true)
bool(false)
int(1)
bool(false)
bool(true)
bool(true)
Array index out of bounds: index 2, size 2
int(30)
bool(true)
bool(true)
bool(true)
bool(true)
checked past end
checked empty window
checked before tail
int(200)
int(201)
int(102)
int(102)
bool(true)
bool(true)
int(44)
int(102)
int(8)
int(9)
