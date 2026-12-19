--TEST--
Scalar promotion keeps argument order, defaults, conversion and constructor dispatch
--FILE--
<?php
class Entry {
    public function __construct(
        public int $id,
        public string $name,
        public float $score,
        public bool $active = true
    ) {}
}
class ChildEntry extends Entry {
    public function __construct(int $id) {
        parent::__construct($id + 1, 'child', 2.5);
    }
}
function nextId(int &$count): int {
    return ++$count;
}
function makeEntry(mixed $id): Entry {
    return new Entry($id, 'dynamic', 2.0, true);
}
function main(): void {
    $count = 0;
    $a = new Entry(nextId($count), 'id' . nextId($count), 1.5, false);
    var_dump($a->id, $a->name, $a->score, $a->active, $count);
    $b = new Entry(4, 'default', 3.5);
    var_dump($b->active);
    $c = new Entry(name: 'named', id: 5, score: 3.0, active: false);
    var_dump($c->id, $c->name);
    $child = new ChildEntry(7);
    var_dump($child->id);
    var_dump(makeEntry(9)->id);
    try {
        makeEntry([]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
int(1)
string(3) "id2"
float(1.5)
bool(false)
int(2)
bool(true)
int(5)
string(5) "named"
int(8)
int(9)
type error
