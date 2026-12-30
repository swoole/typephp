--TEST--
Native Std aliases keep the original root alive, borrow arguments and copy embedded rows
--FILE--
<?php
#[Native]
class Entry {
    public int $id;
    public function __construct(int $id) { $this->id = $id; }
}
function update(std::vector<Entry> $items): void {
    $a = $items;
    $items = std::vector<Entry>([new Entry(10)]);
    $a->push(new Entry(2));
    unset($items);
    $items = $a;
    $items[0] = new Entry(5);
}
#[Native]
function snapshot(std::vector<Entry> $v): std::vector<Entry> {
    $alias = $v;
    return $alias;
}
function touchRow(std::array<Entry, 2> $row): void { $row[0] = new Entry(88); }
function addEntry(std::vector<Entry> $v): void {
    $v->push(new Entry(12));
}
function choose(bool $flag, std::vector<Entry> $v): void {
    $selected = $flag ? $v : std::vector<Entry>();
    $selected->push(new Entry(11));
    addEntry(match ($flag) { true => $v, false => $selected });
    var_dump($selected->count(), $v->count());
}
function main(): void {
    $v = std::vector<Entry>([new Entry(1)]);
    $b = $v;
    update($b);
    var_dump($v === $b, $v->count(), $v[0]->id, $v[1]->id);
    $v = std::vector<Entry>();
    $c = $b;
    unset($b);
    for ($i = 0; $i < 20000; ++$i) { $tmp = new Entry($i); }
    var_dump($v->count(), $c[0]->id);
    $copy = snapshot($c);
    $copy->clear();
    var_dump($c->count());
    choose(false, $c);
    choose(true, $c);
    $matrix = std::array<Entry, [2, 2]>();
    $matrix[0][0] = new Entry(6);
    $row = $matrix[0];
    $row[0]->id = 7;
    touchRow($matrix[0]);
    var_dump($matrix[0][0]->id);
    $row[0] = new Entry(8);
    var_dump($matrix[0][0]->id, $row[0]->id);
}
?>
--EXPECT--
bool(true)
int(2)
int(5)
int(2)
int(0)
int(5)
int(2)
int(2)
int(2)
int(4)
int(4)
int(7)
int(7)
int(8)
