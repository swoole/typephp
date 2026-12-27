--TEST--
Native queries preserve identity, eager slot checks, narrowed values and evaluation order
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
class Table {
    public std::vector<Row> $rows;
}
#[Native]
function makeRows(): std::vector<Row> {
    $v = std::vector<Row>();
    $v->push(new Row(10));
    $v->push(new Row(20));
    return $v;
}
#[Native]
function takeLast(std::vector<Row> $v): Row {
    return $v->filter(fn(Row $r): bool => $r->id > 0)->last();
}
#[Native]
function clearAndReturn(std::vector<Row> $v, Row $needle): Row {
    $v->clear();
    return $needle;
}
function main(): void {
    $a = new Row(100);
    $b = new Row(200);
    $c = new Row(100);
    $other = new Row(100);
    $v = std::vector<Row>();
    $v->push($b);
    $v->push($a);
    $v->push($c);
    $v->push($a);
    $first = $v->filter(fn(Row $r): bool => $r->id === 100)->first();
    $last = $v->filter(fn(Row $r): bool => $r !== $a)->map(fn(Row $r): Row => $r)->last();
    var_dump($first === $a, $last === $c, takeLast($v) === $a);
    var_dump($v->filter(fn(Row $r): bool => $r->id === 100)->contains($c));
    var_dump($v->filter(fn(Row $r): bool => $r->id === 100)->contains($other));
    var_dump($v->filter(fn(Row $r): bool => $r->id === 100)->indexOf($c));
    var_dump($v->filter(fn(Row $r): bool => $r->id === 100)->indexOf($a));
    var_dump($v->filter(fn(Row $r): bool => true)->indexOf($other));
    var_dump($v->filter(fn(Row $r): bool => $r === $other)->isEmpty());
    var_dump($v->map(fn(Row $r): uint8 => $r->id * 10)->first());
    var_dump($v->map(fn(Row $r): uint8 => $r->id * 10)->indexOf(488));
    var_dump($v->map(fn(Row $r): float32 => $r->score + 1.0)->last() === 16777216.0);
    var_dump($v->map(fn(Row $r): float32 => $r->score + 1.0)->contains(16777217.0));

    $table = new Table();
    $table->rows->push($c);
    var_dump($table->rows->filter(fn(Row $r): bool => $r->id > 0)->first() === $c);
    $tree = std::orderedMap<uint16, Row>();
    $tree[500] = $b;
    $tree[10] = $a;
    var_dump($tree->filter(fn(Row $r): bool => $r !== $c)->values()->last() === $b);
    var_dump($tree->filter(fn(Row $r): bool => $r === $a)->keys()->first());
    $m = std::map<string, Row>();
    $m['a'] = $a;
    $m['b'] = $b;
    var_dump($m->filter(fn(Row $r): bool => $r->id > 150)->contains($b));
    var_dump($m->values()->filter(fn(Row $r): bool => $r !== $a)->last() === $b);

    $slots = std::array<Row, 3>();
    $slots[0] = $a;
    $slots[2] = $b;
    var_dump($slots->slice(0, 1)->filter(fn(Row $r): bool => true)->first() === $a);
    var_dump($slots->slice(-1)->map(fn(Row $r): int => $r->id)->last());
    var_dump($slots->slice(0)->indexOf(null));
    $skip = false;
    var_dump($skip && $slots->filter(fn(Row $r): bool => true)->contains($a));
    var_dump($skip ? $slots->map(fn(Row $r): int => $r->id)->first() : 99);
    try {
        $slots->filter(fn(Row $r): bool => true)->first();
    } catch (Error $e) { echo "checked first\n"; }
    try {
        $slots->filter(fn(Row $r): bool => true)->last();
    } catch (Error $e) { echo "checked last\n"; }
    try {
        $slots->map(fn(Row $r): int => $r->id)->isEmpty();
    } catch (Error $e) { echo "checked empty\n"; }
    try {
        $slots->filter(fn(Row $r): bool => true)->contains($a);
    } catch (Error $e) { echo "checked contains\n"; }
    try {
        $slots->filter(fn(Row $r): bool => true)->indexOf($a);
    } catch (Error $e) { echo "checked index\n"; }
    $slots[1] = $c;
    var_dump($slots->filter(fn(Row $r): bool => $r !== $c)->indexOf($b));

    $empty = std::vector<Row>();
    var_dump($empty->filter(fn(Row $r): bool => true)->isEmpty());
    var_dump($empty->filter(fn(Row $r): bool => true)->contains($a));
    var_dump($empty->filter(fn(Row $r): bool => true)->indexOf($a));
    try {
        $empty->filter(fn(Row $r): bool => true)->first();
    } catch (UnderflowException $e) { echo "empty first\n"; }
    try {
        $v->filter(fn(Row $r): bool => false)->last();
    } catch (UnderflowException $e) { echo "empty last\n"; }

    // A callback with effects must still run on every occurrence, including duplicates.
    var_dump($v->map(fn(Row $r): int => $r->touch())->first(), $a->id, $c->id);
    var_dump($v->filter(fn(Row $r): bool => true)->contains(clearAndReturn($v, $b)), $v->isEmpty());
    $first->id = 9;
    var_dump($a->id);
    $saved = makeRows()->filter(fn(Row $r): bool => $r->id > 10)->first();
    for ($i = 0; $i < 100000; ++$i) {
        $discard = new Row($i);
    }
    var_dump($saved->id);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
int(1)
int(0)
int(-1)
bool(true)
int(208)
int(1)
bool(true)
bool(true)
bool(true)
bool(true)
int(10)
bool(true)
bool(true)
bool(true)
int(200)
int(1)
bool(false)
int(99)
checked first
checked last
checked empty
checked contains
checked index
int(1)
bool(true)
bool(false)
int(-1)
empty first
empty last
int(201)
int(102)
int(101)
bool(true)
bool(true)
int(9)
int(20)
