--TEST--
Reference updates retain the last binding and restart safely on shared rows and aliased cells
--FILE--
<?php
function main(): void {
    for ($i = 1; $i <= 2; ++$i) {
        $data = [1, 2, 3];
        $copy = $data;
        foreach ($data as &$value) {
            $value += $i;
        }
        $value = 42;
        unset($value);
        echo json_encode([$data, $copy]), "\n";
        $row = ['x' => 10];
        $rows = [$row, $row];
        foreach ($rows as &$item) {
            $item['x'] -= $i;
        }
        $item['x'] = 77;
        unset($item);
        echo json_encode([$row, $rows]), "\n";
        $n = std::any(2);
        $shared = [1, &$n, &$n];
        foreach ($shared as &$ref) {
            $ref += $i;
        }
        unset($ref);
        echo json_encode([$shared, $n]), "\n";
        $values = [1, 2, 3, 4, null, 9];
        unset($values[1]);
        $j = $i - 1;
        $sum = 0;
        while (isset($values[$j])) {
            $sum += $values[$j];
            $j++;
        }
        echo $sum, " ", $j, "\n";
    }
}
?>
--EXPECT--
[[2,3,42],[1,2,3]]
[{"x":10},[{"x":9},{"x":77}]]
[[2,4,4],4]
1 1
[[3,4,42],[1,2,3]]
[{"x":10},[{"x":8},{"x":77}]]
[[3,6,6],6]
0 1
