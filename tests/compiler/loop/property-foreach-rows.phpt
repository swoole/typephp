--TEST--
Property foreach retains last bindings for mixed keys, nested rows, empty rows and break
--FILE--
<?php
class LoopRows {
    public array $data = ['a' => 1, 'b' => 2, -8 => 3];
    public array $rows = [['a'=>1, 'b'=>2], [], [3,4], []];
}
function main(): void {
    $o = new LoopRows();
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        foreach ($o->data as $k => $v) {
            $sum += ($o->data[$k] ?? 9) + $v;
        }
        foreach ($o->rows as $row) {
            foreach ($row as $item) {
                $sum += $item;
            }
        }
        echo json_encode([$sum, $k, $v, $row, $item]), "\n";
        if ($i === 0) {
            $o->data = ['a' => 1, 'b' => null, 'z' => '2'];
            $o->rows = [[1, 2], [3, '4']];
        } elseif ($i === 1) {
            $o->data = [0, 1, 2];
            $o->rows = [[], []];
        } else {
            $o->data = [];
            $o->rows = [];
        }
    }
    $o->rows = [[1, 4], [3, 6], [8]];
    foreach ($o->rows as $row) {
        foreach ($row as $item) {
            if ($item > 5) {
                break 2;
            }
            $sum += $item;
        }
    }
    echo json_encode([$sum, $row, $item]), "\n";
}
?>
--EXPECT--
[22,-8,3,[],4]
[47,"z","2",[3,"4"],"4"]
[53,2,2,[],"4"]
[53,2,2,[],"4"]
[61,[3,6],6]
