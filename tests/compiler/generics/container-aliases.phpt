--TEST--
Whole Std assignments share identity while parameter rebinding and explicit copies stay local
--FILE--
<?php
function edit(std::vector<int> $v, std::vector<int> $other): void {
    $local = $v;
    $local->push(2);
    $v = $other;
    $v[0] = 7;
    $v = std::vector<int>([99]);
    unset($v);
}
function main(): void {
    $v = std::vector<int>([1]);
    $a = $v;
    $other = std::vector<int>([3]);
    edit($a, $other);
    var_dump($a === $v, $a !== $other, $v->sum(), $other[0]);
    $copy = $a->copy();
    $copy[0] = 8;
    $a = $a;
    var_dump($a !== $copy, $v[0]);
    unset($a);
    $a = $other;
    $a->push(5);
    var_dump($other->sum(), $v->sum());
    $map = std::map<int, int>([1]);
    $m = $map;
    $m[0] = 2;
    $tree = std::orderedMap<string, int>();
    $t = $tree;
    $tree['x'] = 4;
    var_dump($map[0], $t['x']);
    $fixed = std::array<int, 2>([4, 5]);
    $saved = $fixed;
    $saved[1] = 9;
    var_dump($fixed[1]);
    $fixed = std::array<int, 2>();
    var_dump($saved[1], $fixed[1]);
    foreach ($v as $i) {
        $guarded = $v;
        try { $guarded->clear(); } catch (Error $e) { echo "guard\n"; }
        break;
    }
}
?>
--EXPECT--
bool(true)
bool(true)
int(3)
int(7)
bool(true)
int(1)
int(12)
int(3)
int(2)
int(4)
int(9)
int(9)
int(0)
guard
