--TEST--
Nested arithmetic checks numeric keys and sharing, and loop bounds observe mutations
--FILE--
<?php
class ArithmeticRows {
    public array $rows = [2 => ['x' => 5], '02' => ['x' => 7]];
}

function main(): void {
    $obj = new ArithmeticRows();
    $copy = $obj->rows;
    $limits = ['first' => 7, 'second' => '3'];
    $count = 0;
    for ($i = 0; $i < 3; $i++) {
        $k = ($i & 1) ? '2' : '02';
        $obj->rows[$k]['x'] += $i & 3;
        $obj->rows[$k]['x'] *= 2;
        $obj->rows[$k]['x'] -= 1;
        $present = in_array($i, $obj->rows[$k] ?? [], true);
        echo json_encode([$present, $obj->rows]), "\n";
        $name = ($i & 1) ? 'first' : 'second';
        for ($j = 0; $j < ($limits[$name] ?? 4); $j++) {
            $count += $j;
            if ($j === 1) {
                unset($limits[$name]);
            }
        }
    }
    echo json_encode([$copy, $count]), "\n";
}
?>
--EXPECT--
[false,{"2":{"x":5},"02":{"x":13}}]
[false,{"2":{"x":11},"02":{"x":13}}]
[false,{"2":{"x":11},"02":{"x":29}}]
[{"2":{"x":5},"02":{"x":7}},18]
