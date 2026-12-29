--TEST--
Array property reads and updates respect COW, numeric keys, lazy defaults and references
--FILE--
<?php
class PropertyTable {
    public array $rows = ['one' => ['a' => '0']];
    public array $values = [1, 2];
    public static array $cache = [];
}
class TableOwner {
    public ?PropertyTable $child = null;
}
function defaultNumber(): int {
    echo "default\n";
    return 8;
}
function main(): void {
    $owner = new TableOwner();
    $table = new PropertyTable();
    $rows = $table->rows;
    $snapshot = $table->values;
    for ($i = 0; $i < 3; $i++) {
        $key = ($i === 0) ? '0' : '02';
        echo (int)isset($owner->child->values[$key]), (int)empty($table->rows['one']['a']), "\n";
        $table->values[$key] ??= defaultNumber();
        $table->values[$key] += $i & 3;
        $table->values[$key] -= 1;
        $table->rows['one']['a'] = 'yes';
        $table->rows['one'][$key] ??= $i;
        $sum = 0;
        $sum += (int)$table->rows['one'][$key];
        PropertyTable::$cache[$key] = $i + 2;
        $sum += PropertyTable::$cache[$key] ?? 10;
        echo $sum, "\n";
        $owner->child = $table;
    }
    $alias = std::any(3);
    $table->values[0] = &$alias;
    for ($i = 0; $i < 2; $i++) {
        $table->values[0] += 4;
        $table->values[] = $i;
        echo array_push($table->values, 22), " ", array_pop($table->values), "\n";
    }
    echo json_encode([$alias, $snapshot, $rows, $table->values, $table->rows]), "\n";
    $table->values = [1, 2, 3];
    $snapshot = $table->values;
    for ($i = 0; $i < 2; $i++) {
        echo array_shift($table->values), " ", array_push($table->values, $i), "\n";
    }
    echo json_encode([$snapshot, $table->values]), "\n";
}
?>
--EXPECT--
01
2
00
default
4
10
5
5 22
6 22
[11,[1,2],{"one":{"a":"0"}},{"0":11,"1":2,"02":9,"2":0,"3":1},{"one":{"a":"yes","0":0,"02":1}}]
1 3
2 3
[[1,2,3],[3,0,1]]
