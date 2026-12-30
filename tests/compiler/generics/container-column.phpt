--TEST--
Column projects declared properties from Zend and Native containers into typed vectors
--FILE--
<?php
final class Item {
    public string $name;
    public function __construct(string $name) { $this->name = $name; }
}
#[Native]
class Entry {
    public int $id;
    public function __construct(int $id) { $this->id = $id; }
}
function main(): void {
    $map = std::orderedMap<string, Item>();
    $map['b'] = new Item('second');
    $map['a'] = new Item('first');
    $names = $map->column('name');
    var_dump($names[0], $names[1]);
    $v = std::vector<Entry>();
    $v->push(new Entry(3));
    $v->push(new Entry(5));
    $w = $v->merge($v);
    $w->transform(fn(Entry $e): Entry => new Entry($e->id + 1));
    var_dump($w->column('id')->sum(), $v->column('id')->sum());
    var_dump($w->removeIf(fn(Entry $e): bool => $e->id === 4), $w->first()->id);
    $empty = std::array<Entry, 1>();
    try { $empty->column('id')->count(); } catch (Error $e) { echo "null\n"; }
}
?>
--EXPECT--
string(5) "first"
string(6) "second"
int(20)
int(8)
int(2)
int(6)
null
