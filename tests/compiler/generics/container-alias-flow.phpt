--TEST--
Typed property reads, mixed arguments, delayed aliases and checked row assignments
--FILE--
<?php
class State {
    public std::vector<int> $values;
    public std::array<int, [2, 3]> $matrix;
    public static std::array<int, 3> $row;
}
function dynamicEdit(mixed $value): void {
    $v = $value->toStdVector<int>();
    $v->push(4);
}
function dynamicRow(mixed $value): void {
    $r = $value->toStdArray<int, 3>();
    $r[2] = 55;
}
function checked(bool $init): void {
    $dest = std::vector<int>([3]);
    if ($init) { $source = std::vector<int>([5]); }
    try { $dest = $source; } catch (Error $e) { echo "unbound\n"; }
    var_dump($dest[0]);
}
function main(): void {
    $s = new State();
    $v = std::vector<int>([1, 2]);
    $s->values = $v;
    $a = $s->values;
    $s->values = std::vector<int>([10]);
    dynamicEdit($a);
    var_dump($v->sum(), $a === $v, $s->values[0]);
    $old = std::any(null);
    $old = $v;
    dynamicEdit($old);
    var_dump($a->count());
    $s->matrix[1][2] = 12;
    dynamicRow($s->matrix[1]);
    $r = $s->matrix[1];
    $r[2] = 9;
    State::$row = $s->matrix[1];
    $rs = State::$row;
    $rs[2] = 10;
    var_dump($s->matrix[1][2], $r[2], State::$row[2]);
    $x = $y = $v;
    $x->push(6);
    var_dump($y === $a, $y->last());
    $i = 1;
    $r1 = $r2 = $s->matrix[$i++];
    $r1[0] = 17;
    var_dump($r2[0], $s->matrix[1][0], $i);
    $selected = true ? $r1 : $s->matrix[0];
    $selected[1] = 21;
    var_dump($r2[1]);
    checked(false);
    checked(true);
}
?>
--EXPECT--
int(7)
bool(true)
int(10)
int(4)
int(12)
int(9)
int(10)
bool(true)
int(6)
int(17)
int(0)
int(2)
int(21)
unbound
int(3)
int(5)
