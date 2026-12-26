--TEST--
Sequence algorithms use typed storage, ordered slicing and checked unordered removal
--FILE--
<?php
function main(): void {
    $v = std::vector<uint8>([10, 20, 30, 40, 50]);
    var_dump($v->indexOf(276), $v->indexOf(7), $v->swapRemove(1), $v[1], $v->count());
    $v->reverse();
    $part = $v->slice(-3, -1);
    $v->sort();
    var_dump($part->first(), $part->last(), $v->first(), $v->last(), $v->slice(100)->count());
    var_dump($v->swapRemove(3), $v->count());
    try { $v->swapRemove(-1); } catch (OutOfBoundsException $e) { echo "negative\n"; }
    try { $v->swapRemove(3); } catch (OutOfBoundsException $e) { echo "end\n"; }
    $a = std::array<string, 3>(['beta', 'alpha', 'gamma']);
    $a->sort();
    var_dump($a->first(), $a->indexOf('beta'), $a->slice(1)->count());
    $a->reverse();
    var_dump($a->last());
    $bits = std::vector<bool>([true, false, false]);
    $bits->sort();
    $bits->reverse();
    var_dump($bits->swapRemove(0), $bits->first());
    $m = std::array<int16, [2, 2]>([[1, 2], [3, 4]]);
    $row = $m->first();
    $m->reverse();
    var_dump($m->indexOf($row), $m[0][0]);
}
?>
--EXPECT--
int(1)
int(-1)
int(20)
int(50)
int(4)
int(30)
int(50)
int(10)
int(50)
int(0)
int(50)
int(3)
negative
end
string(5) "alpha"
int(1)
int(2)
string(5) "alpha"
bool(true)
bool(false)
int(1)
int(3)
