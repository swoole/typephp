--TEST--
Nested property updates and folds preserve aliases, missing keys and loop bindings
--FILE--
<?php
class MatrixData {
    public array $values = ['a' => 2, 'bbb' => 4];
    public array $rows = ['a' => ['v' => 2], 'b' => []];
}
function keySize(string $key): int {
    return strlen($key);
}
function otherSize(string $key): int {
    return strlen($key) + 1;
}
function main(): void {
    $o = new MatrixData();
    $copy = $o->rows;
    $s = 0;
    for ($i = 0; $i < 4; $i++) {
        $g = ($i & 1) ? 'a' : 'b';
        $o->rows[$g]['v'] = ($o->rows[$g]['v'] ?? 7) + ($i & 3);
        foreach ($o->values as $k => $v) {
            $s += keySize((string)$k);
        }
        foreach ($o->values as $k => $v) {
            $s += otherSize((string)$k);
        }
        foreach ($o->values as $x) {
            foreach ($o->rows['a'] as $y) {
                if ($x + $y > 8) {
                    break 2;
                }
                $s += $x + $y;
            }
        }
        echo json_encode([$s, $x, $y, $o->rows]), "\n";
        if ($i === 0) {
            $o->rows['a'] = ['v' => null, 'z' => '3'];
        } elseif ($i === 1) {
            $o->rows['a'] = [];
        }
    }
    echo json_encode($copy), "\n";
}
?>
--EXPECT--
[20,4,2,{"a":{"v":2},"b":{"v":7}}]
[30,2,8,{"a":{"v":8,"z":"3"},"b":{"v":7}}]
[40,4,8,{"a":[],"b":{"v":9}}]
[50,2,10,{"a":{"v":10},"b":{"v":9}}]
{"a":{"v":2},"b":[]}
