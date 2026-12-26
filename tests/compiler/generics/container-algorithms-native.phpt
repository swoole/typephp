--TEST--
Native algorithm results retain identity, keep partial output rooted and preserve typed returns
--FILE--
<?php
#[Native]
class Entry {
    public int $id;
    public function __construct(int $id) { $this->id = $id; }
}
#[Native]
function keep(std::vector<Entry> $items, std::func<(Entry): bool> $predicate): std::vector<Entry> {
    return $items->filter($predicate)->slice(0, 2);
}
#[Native]
function makeEntries(std::vector<int> $ids): std::vector<Entry> {
    return $ids->map(fn(int $id): Entry => new Entry($id));
}
function main(): void {
    $a = new Entry(3);
    $b = new Entry(2);
    $c = new Entry(3);
    $v = std::vector<Entry>();
    $v->push($a);
    $v->push($b);
    $v->push($c);
    var_dump($v->indexOf($b), $v->indexOf(new Entry(3)));
    $v->sort(fn(Entry $l, Entry $r): int => $l->id <=> $r->id);
    var_dump($v->first() === $b, $v[1] === $a, $v->last() === $c);
    $saved = keep($v, fn(Entry $e): bool => $e->id === 3);
    $v->reverse();
    var_dump($v->swapRemove(1) === $a, $v->last() === $b);
    var_dump($saved->first() === $a, $saved->last() === $c);
    $chosen = $saved->reduce(fn(Entry $acc, Entry $next): Entry => $next, $b);
    var_dump($chosen === $c);
    var_dump($v->reduce(fn(int $sum, Entry $e): int => $sum + $e->id, 0));
    $ids = $v->map(fn(Entry $e): int => $e->id);
    $again = makeEntries($ids);
    var_dump($again->first()->id, $again->last()->id);
    $m = std::map<uint16, Entry>();
    $m[300] = $a;
    $selected = $m->filter(fn(Entry $x): bool => $x->id > 0);
    $m->clear();
    var_dump($selected[300] === $a);
    $rows = std::vector<int>();
    for ($i = 0; $i < 5000; $i++) {
        $rows->push($i);
    }
    $all = makeEntries($rows);
    var_dump($all->count(), $all->first()->id, $all[1234]->id, $all->last()->id);
    $empty = std::array<Entry, 1>();
    try { $empty->filter(fn(Entry $e): bool => true)->count(); }
    catch (Error $e) { echo "null\n"; }
}
?>
--EXPECT--
int(1)
int(-1)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
int(5)
int(3)
int(2)
bool(true)
int(5000)
int(0)
int(1234)
int(4999)
null
