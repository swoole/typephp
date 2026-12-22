--TEST--
Integer array operations respect snapshots, nested fallback, mixed values and reference targets
--FILE--
<?php
function combine_values($a, $b) { return $a * 10 + $b; }
function combine(array $arguments): void {
    echo call_user_func_array('combine_values', $arguments), "\n";
}
function aggregate(array $values): void {
    $total = 0;
    $total += ($values['z'] ?? 4) + (isset($values['x']) ? 1 : 0) + $values['x'];
    echo $total, "\n";
}
function unpack_values(array $data): void {
    [$first, [$second, $third]] = $data;
    echo $first, '/', $second, '/', $third, "\n";
}
function main(): void {
    $n = std::any(5);
    $row = [2, [&$n, 8]];
    $copy = $row;
    $row[0] = 9;
    unpack_values($row);
    unpack_values($copy);
    unpack_values([4, ['a', 'b']]);
    unpack_values([4, [1 => 22, 0 => 11]]);
    aggregate(['x' => 4]);
    aggregate(['x' => '7', 'z' => null]);
    aggregate(['x' => 3, 'z' => &$n]);
    combine([1, 2]);
    combine(['b' => 3, 'a' => 2]);
    combine([&$n, 0]);

    $sum = 0;
    $rows = [[1, 2], [3, '4', 5], [1 => 6], [], [7, 8]];
    foreach ($rows as $rowValue) {
        foreach ($rowValue as $key => $v) { $sum += $v; }
    }
    echo $sum, '/', $key, '/', $v, "\n";
    $array = [1, 2];
    $snapshot = $array;
    echo array_push($array, 7), '/', array_pop($array), '/', current($array), '/', count($snapshot), "\n";
    $values = ['4', 3, -2, 0];
    echo implode(',', array_filter($values, fn($v) => $v % 2 === 0)), "\n";
    $s = 'abc123';
    for ($i = 0; $i < 3; $i++) {
        echo preg_match('/([0-9]+)/', $s, $matches), '/', $matches[1] ?? '-', "\n";
        $s = $i === 0 ? 'abc456' : 'abc';
    }
}
?>
--EXPECT--
9/5/8
2/5/8
4/a/b
4/11/22
9
12
9
12
23
50
36/1/8
3/7/1/2
4,-2,0
1/123
1/456
0/-
