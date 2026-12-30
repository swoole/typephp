--TEST--
Native fixed array results share caller storage across early returns and keep local exception paths isolated
--FILE--
<?php
#[Native]
class Row {
    public function __construct(public int $id) {}
}

#[Native]
function grid(Row $row, int $mode): std::array<Row, [2, 2]> {
    $a = std::array<Row, [2, 2]>();
    $a[0][0] = $row;
    if ($mode === 0) { return $a; }
    if ($mode < 0) { throw new RuntimeException('partial result'); }
    $a[1][1] = new Row(7);
    return $a;
}

#[Native]
function forward(Row $row, int $mode): std::array<Row, [2, 2]> {
    if ($mode === 0) { return grid($row, 0); }
    $result = grid($row, $mode);
    $result[0][1] = new Row(8);
    return $result;
}

#[Native]
function recover(Row $row): std::array<Row, [2, 2]> {
    try {
        if ($row->id > 0) { return forward($row, -1); }
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    return std::array<Row, [2, 2]>();
}

function main(): void {
    $row = new Row(3);
    $a = forward($row, 1);
    $b = forward($row, 0);
    $row->id = 4;
    echo $a[0][0]->id, ' ', $a[0][1]->id, ' ', $a[1][1]->id, "\n";
    var_dump(isset($b[0][0]), isset($b[0][1]), isset($b[1][1]));
    try { $a = forward($row, -1); }
    catch (RuntimeException $e) { echo $a[0][1]->id, "\n"; }
    $a = recover($row);
    var_dump(isset($a[0][0]), isset($a[1][1]));
}
?>
--EXPECT--
4 8 7
bool(true)
bool(false)
bool(false)
8
partial result
bool(false)
bool(false)
