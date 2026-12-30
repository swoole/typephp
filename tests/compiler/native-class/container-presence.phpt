--TEST--
Native container isset and empty evaluate indices once and short-circuit missing entries before property reads
--FILE--
<?php
#[Native]
class Row {
    public int $id = 0;
    public ?Row $next;
    public std::vector<Row> $children;
}

#[Native]
function rows(): std::vector<Row> {
    return std::vector<Row>([new Row()]);
}

function keyOf(string $label): string {
    echo $label;
    return 'k';
}

function indexOf(int $index): int {
    echo $index;
    return $index;
}

function check(bool $init): void {
    if ($init) {
        $v = std::vector<Row>(2);
        $v[0] = new Row();
        $m = std::map<string, Row>(['k' => $v[0]]);
        $o = std::orderedMap<int, Row>([3 => $v[0]]);
        $a = std::array<Row, [2, 2]>();
        $a[1][0] = $v[0];
    }
    var_dump(isset($v[0]->id), empty($v[0]->id));
    var_dump(isset($v[1]->id), empty($v[2]->id), isset($v[-1]->id));
    var_dump(isset($m[keyOf('a')]), empty($m[keyOf('b')]->id));
    var_dump(isset($m[keyOf('c')]->id, $m[keyOf('d')]->id));
    var_dump(isset($o[3]->id), empty($o[4]->id));
    var_dump(isset($a[indexOf(1)][indexOf(0)]->id), empty($a[0][0]->id));
    var_dump(isset($a[indexOf(3)][indexOf(1)]->id));
    if ($init) {
        var_dump(isset($m['k']->next->id));
        $v[0]->next = new Row();
        $v[0]->next->id = 9;
        var_dump(isset($m['k']->next->id), empty($o[3]->next->id));
        unset($m);
        var_dump(isset($m[keyOf('e')]->id));
    }
}

function main(): void {
    check(false);
    check(true);
    var_dump(isset(rows()[0]->id), empty(rows()[2]->id));
    $row = new Row();
    $row->children[] = new Row();
    var_dump(isset($row->children[0]->id), empty($row->children[1]->id));
}
?>
--EXPECT--
bool(false)
bool(true)
bool(false)
bool(true)
bool(false)
abbool(false)
bool(true)
cbool(false)
bool(false)
bool(true)
10bool(false)
bool(true)
31bool(false)
bool(true)
bool(true)
bool(false)
bool(true)
bool(false)
abbool(true)
bool(true)
cdbool(true)
bool(true)
bool(true)
10bool(true)
bool(true)
31bool(false)
bool(false)
bool(true)
bool(false)
ebool(false)
bool(true)
bool(true)
bool(true)
bool(true)
