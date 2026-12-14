--TEST--
Computed array keys and row literals snapshot values, preserving holes and the internal array pointer
--FILE--
<?php
function indexRows(array $out, array $rows): array {
    foreach ($rows as $row) {
        $out[$row['id']] = $row['label'];
    }
    return $out;
}
function project(array $rows): array {
    $out = [];
    foreach ($rows as $row) {
        $out[] = ['id'=>$row['id'], 'name'=>$row['label']];
    }
    return $out;
}
function labelValue(): mixed { return 'a'; }
function main(): void {
    $label = labelValue();
    $rows = [['id'=>2,'label'=>&$label],['id'=>3,'label'=>'b'],['id'=>0,'label'=>'c']];
    $input = [7, 8];
    next($input);
    $indexed = indexRows($input, $rows);
    $copy = project($rows);
    $label = 'changed';
    echo key($indexed), ':', json_encode($indexed), ':', json_encode($input), "\n";
    echo json_encode($copy), "\n";
    unset($indexed[1]);
    echo json_encode(indexRows($indexed, [['id'=>4,'label'=>4], ['id'=>1,'label'=>1],
        ['id'=>'01','label'=>'zero'],['id'=>-3,'label'=>false]])), "\n";
}
?>
--EXPECT--
1:["c",8,"a","b"]:[7,8]
[{"id":2,"name":"a"},{"id":3,"name":"b"},{"id":0,"name":"c"}]
{"0":"c","2":"a","3":"b","4":4,"1":1,"01":"zero","-3":false}
