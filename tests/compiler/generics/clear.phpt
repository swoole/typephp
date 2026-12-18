--TEST--
clear preserves container bindings, fixed dimensions and typed array copy-on-write
--FILE--
<?php
function reset_items(std::vector<int> $items): void {
    $items->clear();
    $items[] = 8;
}
function main(): void {
    $v = std::vector<int>([1, 2]);
    $alias = $v->toStdVector<int>();
    reset_items($v);
    var_dump(count($alias), $alias[0]);
    $m = std::map<string, int>(['one' => 1]);
    $o = std::orderedMap<int, string>(['name']);
    $m->clear();
    $o->clear();
    var_dump(count($m), count($o));
    $a = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $a->clear();
    var_dump(count($a), $a[1][1]);
    $l = std::list<int>([1]);
    $d = std::dict<string, int>(['two' => 2]);
    $copy = $l;
    $l->clear();
    $d->clear();
    $l[] = 4;
    var_dump($l[0], $copy[0], count($d));
}
?>
--EXPECT--
int(1)
int(8)
int(0)
int(0)
int(2)
int(0)
int(4)
int(1)
int(0)
