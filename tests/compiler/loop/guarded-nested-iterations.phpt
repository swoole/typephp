--TEST--
Nested integer folds preserve jump levels, final bindings and fallback on aliased or mixed values
--FILE--
<?php
function scanPairs(array $outer, array $inner): void
{
    $sum = 0;
    $finished = 0;
    foreach ($outer as $x) {
        foreach ($inner as $y) {
            if ($y === 2) continue;
            if ($x + $y > 10) break 2;
            $sum += 1;
        }
        $finished++;
    }
    echo json_encode([$sum, $finished, $x ?? null, $y ?? null]), "\n";
}
function updateCells(array $rows): void
{
    foreach ($rows as &$v) {
        $v = ($v ?? 0) + 1;
    }
    $v = 9;
    unset($v);
    echo json_encode($rows), "\n";
}
function bumpCell(array &$values, int $key, int $delta): void
{
    $values[$key] = ($values[$key] ?? 0) + $delta;
}
function main(): void
{
    scanPairs([], [8]);
    scanPairs([1], []);
    scanPairs([1, 5, 9], [1, 2, 4, 7]);
    scanPairs([1, 5], [1, '2', 6]);
    scanPairs(['4'], [1, 8]);
    scanPairs([1, 5], [1, 2, 3]);
    scanPairs([PHP_INT_MAX], [1]);
    $rows = [3, 4, 5];
    updateCells($rows);
    echo json_encode($rows), "\n";
    updateCells([1, null, 3]);
    $a = [7];
    $ref =& $a[0];
    $copy = $a;
    bumpCell($a, 0, 1);
    bumpCell($a, -1, -3);
    bumpCell($a, 2, 5);
    echo json_encode([$ref, $copy, $a]), "\n";
}
?>
--EXPECT--
[0,0,null,null]
[0,1,1,null]
[5,1,5,7]
[5,1,5,6]
[1,0,"4",8]
[4,2,5,3]
[0,0,9223372036854775807,1]
[4,5,9]
[3,4,5]
[2,1,9]
[8,[8],{"0":8,"-1":-3,"2":5}]
