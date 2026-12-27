--TEST--
Native indexed pipelines preserve slot checks, object identity, keys, defaults and operand order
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
    $rows = std::vector<Row>();
    $rows->push(new Row(7));
    $rows->push(new Row(8));
    return $rows;
}
#[Native]
function at(std::vector<Row> $rows, int $pos): Row {
    return $rows->filter(fn(Row $r): bool => $r->id === 100)[$pos];
}
#[Native]
function resetKey(std::vector<Row> $rows): int {
    $rows->clear();
    return 0;
}
#[Native]
function resetDefault(std::vector<Row> $rows, Row $fallback): Row {
    $rows->clear();
    return $fallback;
}

function main(): void {
    $a = new Row(100);
    $b = new Row(200);
    $c = new Row(100);
    $v = std::vector<Row>();
    $v->push($b);
    $v->push($a);
    $v->push($c);
    $pos = 1;
    var_dump(at($v, $pos) === $c);
    var_dump($v->map(fn(Row $r): Row => $r)[$pos] === $a);
    var_dump($v->filter(fn(Row $r): bool => $r !== $a)->getOrDefault(1, $a) === $c);
    var_dump($v->filter(fn(Row $r): bool => $r === $a)->getOrDefault(1, $b) === $b);
    var_dump($v->filter(fn(Row $r): bool => false)->getOrDefault(0, null) === null);
    var_dump($v->filter(fn(Row $r): bool => $r === $a)->keyExists(1));
    var_dump($v->filter(fn(Row $r): bool => $r === $a)->keyExists(0));
    var_dump($v->map(fn(Row $r): uint8 => $r->id * 10)[$pos + 1]);
    var_dump($v->map(fn(Row $r): uint8 => $r->id * 10)->getOrDefault(4, 300));
    var_dump($v->map(fn(Row $r): float32 => $r->score + 1.0)[0] === 16777216.0);
    try {
        $bad = $v->filter(fn(Row $r): bool => $r !== $b)[2];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try {
        $bad = $v->filter(fn(Row $r): bool => $r === $b)[-1];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }

    $table = new Table();
    $table->rows->push($c);
    var_dump($table->rows->filter(fn(Row $r): bool => true)[0] === $c);
    $m = std::map<uint16, Row>();
    $m[65535] = $a;
    $m[2] = $b;
    var_dump($m->filter(fn(Row $r): bool => $r->id === 100)[-1] === $a);
    var_dump($m->filter(fn(Row $r): bool => $r === $b)->keyExists(65535));
    var_dump($m->filter(fn(Row $r): bool => $r === $a)->getOrDefault(2, $c) === $c);
    var_dump($m->map(fn(Row $r): uint8 => $r->id * 10)->getOrDefault(-1, 0));
    try {
        $missing = $m->filter(fn(Row $r): bool => $r === $a)[2];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    $tree = std::orderedMap<string, Row>();
    $tree['b'] = $b;
    $tree['a'] = $a;
    var_dump($tree->map(fn(Row $r): Row => $r)['b'] === $b);
    var_dump($tree->filter(fn(Row $r): bool => true)->getOrDefault('z', $c) === $c);
    var_dump($tree->filter(fn(Row $r): bool => $r === $b)->keys()[0]);
    var_dump($tree->values()->slice(-1)->filter(fn(Row $r): bool => true)[0] === $b);

    $slots = std::array<Row, 2>();
    $slots[0] = $a;
    var_dump($slots->slice(0)->keyExists(1), $slots->slice(0)->getOrDefault(1, $c) === null);
    var_dump($slots->slice(0, 1)->filter(fn(Row $r): bool => true)[0] === $a);
    $skip = false;
    var_dump($skip && $slots->map(fn(Row $r): int => $r->id)->keyExists(0));
    try {
        $bad = $slots->filter(fn(Row $r): bool => true)[0];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try {
        $badId = $slots->map(fn(Row $r): int => $r->id)[99];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try {
        $slots->map(fn(Row $r): int => $r->id)->keyExists(0);
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try {
        $slots->filter(fn(Row $r): bool => true)->getOrDefault(-1, $c);
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    $m[7] = null;
    try {
        $m->filter(fn(Row $r): bool => true)->getOrDefault(2, $a);
    } catch (Error $e) { echo $e->getMessage(), "\n"; }

    $seen = $v->map(fn(Row $r): int => $r->touch())[0];
    var_dump($seen, $a->id, $c->id);
    $first = $v->filter(fn(Row $r): bool => true)[resetKey($v)];
    var_dump($first === $b, $v->isEmpty());
    $v->push($a);
    $found = $v->filter(fn(Row $r): bool => true)->getOrDefault(0, resetDefault($v, $c));
    var_dump($found === $a, $v->isEmpty());
    $saved = makeRows()->filter(fn(Row $r): bool => $r->id > 7)[0];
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
bool(true)
bool(false)
bool(true)
int(232)
int(44)
bool(true)
Array index out of bounds: index 2, size 2
Array index out of bounds: index -1, size 1
bool(true)
bool(true)
bool(false)
bool(true)
int(232)
Undefined std container key
bool(true)
bool(true)
string(1) "b"
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
Call on null native object of type row
Call on null native object of type row
Call on null native object of type row
Call on null native object of type row
Call on null native object of type row
int(201)
int(101)
int(101)
bool(true)
bool(true)
bool(true)
bool(true)
int(8)
