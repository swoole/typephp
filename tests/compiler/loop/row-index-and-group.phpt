--TEST--
Foreach row indexes and groups preserve key conversion, COW and fallback order
--FILE--
<?php
function projectRows(array $rows): void {
    $index = [];
    foreach ($rows as $row) {
        $index[$row['key']] = $row;
    }
    $groups = [];
    foreach ($rows as $row) {
        $groups[$row['key']][] = $row;
    }
    $labels = [];
    foreach ($rows as $row) {
        $labels[$row['key']] = $row['value'];
    }
    $values = [];
    foreach ($rows as $row) {
        $values[$row['key']][] = $row['value'];
    }
    echo json_encode([$labels, $values, $row['value']]), "\n";
    $index[2]['value'] = 'changed';
    echo $groups[2][1]['value'], ':', $rows['last']['value'], ':', $row['value'], "\n";
}
function groupValues(array $rows, array $out): array {
    foreach ($rows as $row) {
        $out[$row[0]][] = $row[1];
    }
    return $out;
}
function main(): void {
    $rows = [
        ['key'=>'2', 'value'=>'a'],
        ['key'=>'02', 'value'=>'b'],
        ['key'=>"x\0y", 'value'=>null],
        'last'=>['key'=>2, 'value'=>'c'],
    ];
    projectRows($rows);
    $aliased = null;
    $aliased = 'original';
    $grouped = groupValues([['k', 1], ['k', &$aliased], ['k', 3]], []);
    $aliased = 'modified';
    echo json_encode($grouped), "\n";
    echo json_encode(groupValues([[1, 'new'], [true, 'last']], [1=>['old']])), "\n";
    echo json_encode(groupValues([[1, 'new'], [true, 'last']], [])), "\n";
    echo json_encode(groupValues([], [])), "\n";

    $partial = [];
    $data = [['x', 10], ['x', 20], ['missing'], ['y', 30]];
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        throw new Exception($message);
    });
    try {
        foreach ($data as $entry) {
            $partial[$entry[0]][] = $entry[1];
        }
    } catch (Exception $e) {
        echo $entry[0], ':', json_encode($partial), "\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[{"2":"c","02":"b","x\u0000y":null},{"2":["a","c"],"02":["b"],"x\u0000y":[null]},"c"]
c:c:c
{"k":[1,"original",3]}
{"1":["old","new","last"]}
{"1":["new","last"]}
[]
missing:{"x":[10,20]}
