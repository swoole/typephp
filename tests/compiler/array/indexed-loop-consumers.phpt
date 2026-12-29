--TEST--
Indexed switch, destructuring and union preserve loose comparison, keys and argument values
--FILE--
<?php
function pick(array $item = ['x' => 1]): int {
    return (int)($item['x'] ?? 0);
}
function main(): void {
    $keys = ['a', true, 'b', 0];
    $rows = [[1, 2], [3, 4], ['5', 6], [7, 8]];
    $left = [2 => 'first', 'x' => 11];
    $right = [2 => 'last', 4 => 'next', 'x' => 12];
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        switch ($keys[$i & 3]) {
            case 'a': echo "A"; break;
            case 'b': echo "B"; break;
            default: echo "-";
        }
        [$x, $y] = $rows[$i & 3];
        $sum += $x + $y;
        $sum += pick(['x' => $i & 3]);
        $union = $left + $right;
        $union['x'] = $i;
        echo " ", $sum, " ", number_format($i & 3, 2, '.', ','), " ", json_encode($union), "\n";
    }
    echo json_encode([$left, $right]), "\n";
}
?>
--EXPECT--
A 3 0.00 {"2":"first","x":0,"4":"next"}
A 11 1.00 {"2":"first","x":1,"4":"next"}
B 24 2.00 {"2":"first","x":2,"4":"next"}
- 42 3.00 {"2":"first","x":3,"4":"next"}
[{"2":"first","x":11},{"2":"last","4":"next","x":12}]
