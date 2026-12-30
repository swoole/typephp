--TEST--
Std container bindings survive guarded control flow without skipping checks after unset
--FILE--
<?php
#[Native]
class Row {
    public function __construct(public int $id) {}
}

function guard(int $mode): int {
    if ($mode & 1) { $rows = std::vector<Row>([new Row(4)]); }
    if ($mode & 2) { $values = std::vector<int>([3]); }
    if (!isset($rows, $values) || empty($rows[0]->id) || count($values) === 0) {
        return -1;
    }
    $sum = 0;
    for ($i = 0; $i < count($values); ++$i) {
        $sum += $rows[$i]->id * $values[$i];
    }
    return $sum;
}

function loop(bool $bind): void {
    if ($bind) { $v = std::vector<Row>([new Row(9)]); }
    while (isset($v) && count($v)) {
        echo $v[0]->id, "\n";
        unset($v);
    }
    var_dump(isset($v));
    try {
        echo count($v);
    } catch (Error $e) {
        echo "unbound\n";
    }
}

function main(): void {
    for ($i = 0; $i < 4; ++$i) { echo guard($i), "\n"; }
    loop(false);
    loop(true);
    $stable = std::vector<int>([5]);
    $other = std::vector<int>([6]);
    if (isset($stable, $other)) {
        foreach ([1, 2] as $i) {
            echo $stable[0], ' ', isset($other) ? $other[0] : 0, "\n";
            unset($other);
        }
        echo $stable[0], "\n";
        var_dump(isset($other));
    }
    unset($stable);
}
?>
--EXPECT--
-1
-1
-1
12
bool(false)
unbound
9
bool(false)
unbound
5 6
5 0
5
bool(false)
