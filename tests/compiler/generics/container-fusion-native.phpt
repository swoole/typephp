--TEST--
Native pipelines retain object identity and checked parameters while fusing read-only scalar projections
--FILE--
<?php
#[Native]
class Record {
    public uint8 $id;
    public float32 $score;
    public function __construct(int $id) {
        $this->id = $id;
        $this->score = 16777216.0;
    }
    public function touch(): int {
        $this->id++;
        return $this->id;
    }
}
#[Native]
function choose(std::vector<Record> $rows, Record $selected): std::vector<Record> {
    return $rows->filter(fn(Record $r): bool => $r === $selected)
                ->map(fn(Record $r): Record => $r);
}
#[Native]
function makeRows(): std::vector<Record> {
    $rows = std::vector<Record>();
    for ($i = 0; $i < 5000; ++$i) {
        $rows->push(new Record($i));
    }
    return $rows;
}
function main(): void {
    $a = new Record(100);
    $b = new Record(200);
    $c = new Record(100);
    $v = std::vector<Record>();
    $v->push($a);
    $v->push($b);
    $v->push($c);
    $v->push($a);
    $saved = choose($v, $a);
    var_dump($saved->count(), $saved->first() === $a, $saved->last() === $a);
    $ids = $v->filter(fn(Record $r): bool => $r->id > 0)
             ->map(fn(Record $r): uint8 => $r->id * 10)
             ->filter(fn(uint8 $n): bool => $n > 220);
    var_dump($ids->count(), $ids->first());
    $total = $v->filter(fn(Record $r): bool => $r !== $b)
               ->reduce(fn(uint8 $s, Record $r): uint8 => $s + $r->id, 0);
    var_dump($total);
    $score = $v->map(fn(Record $r): float32 => $r->score + 1.0)
               ->reduce(fn(float $s, float32 $n): float => $s + $n, 0.0);
    var_dump($score === 67108864.0);
    $tree = std::orderedMap<uint16, Record>();
    $tree[500] = $b;
    $tree[2] = $a;
    $copy = $tree->filter(fn(Record $r): bool => $r->id >= 100)->map(fn(Record $r): Record => $r);
    $keys = $tree->filter(fn(Record $r): bool => $r->id === 200)->keys();
    var_dump($copy[500] === $b, $keys->first());
    $map = std::map<string, Record>();
    $map['a'] = $a;
    $map['b'] = $b;
    $same = $map->values()->filter(fn(Record $r): bool => $r === $a);
    var_dump($same->count(), $same->first() === $a);
    $sum = $map->values()->filter(fn(Record $r): bool => $r->id > 0)
               ->reduce(fn(int $s, Record $r): int => $s + $r->id, 0);
    var_dump($sum);
    $slots = std::array<Record, 2>();
    $slots[0] = $a;
    try {
        $slots->filter(fn(Record $r): bool => true)->map(fn(Record $r): int => $r->id)->count();
    } catch (Error $e) { echo "null count\n"; }
    try {
        $slots->map(fn(Record $r): int => $r->id)->first();
    } catch (Error $e) { echo "null first\n"; }
    $slots[1] = $b;
    var_dump($slots->map(fn(Record $r): int => $r->id)->filter(fn(int $x): bool => $x > 150)->count());
    $seen = $v->map(fn(Record $r): int => $r->touch())->first();
    var_dump($seen, $a->id, $b->id, $c->id);
    $v->clear();
    $saved->first()->id = 7;
    var_dump($a->id, $saved->last()->id, $copy[2]->id);
    $roots = makeRows()->filter(fn(Record $r): bool => $r !== $b && $r->id < 2)
                       ->map(fn(Record $r): Record => $r);
    for ($i = 0; $i < 100000; ++$i) {
        $discard = new Record($i);
    }
    $more = makeRows();
    var_dump($roots->count(), $roots->first()->id, $roots->last()->id, $more->count());
}
?>
--EXPECT--
int(2)
bool(true)
bool(true)
int(3)
int(232)
int(44)
bool(true)
bool(true)
int(500)
int(1)
bool(true)
int(300)
null count
null first
int(1)
int(101)
int(102)
int(201)
int(101)
int(7)
int(7)
int(7)
int(40)
int(0)
int(1)
int(5000)
