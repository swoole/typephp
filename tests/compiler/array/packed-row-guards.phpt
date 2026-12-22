--TEST--
Skipped offsets and nested array writes preserve references, holes, order and snapshots
--FILE--
<?php
function main(): void {
    $v = std::any(9);
    $row = [1, 2, 3];
    unset($row[1]);
    [, , $last] = $row;
    echo $last, "\n";
    $rows = [[1, 2, 3], [4, 5, 6], [&$v, 8, 9]];
    $saved = $rows;
    $rows[0][0] = 10;
    $rows[2][0] = 11;
    foreach ($rows as [$left, , $right]) {
        echo $left, '/', $right, "\n";
    }
    echo $saved[0][0], '/', $saved[2][0], '/', $v, "\n";
    foreach ([[1, [2, 3]], [4, ['str', 6]]] as [$head, [, $tail]]) {
        echo $head, '/', $tail, "\n";
    }
}
?>
--EXPECT--
3
10/3
4/6
11/9
1/11/11
1/3
4/6
