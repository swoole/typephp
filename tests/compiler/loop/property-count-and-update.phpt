--TEST--
Nested updates preserve sibling reads and copies and loop bounds observe mutations
--FILE--
<?php
class NestedData {
    public array $data = ['a' => 1, 'b' => 2];
    public ?NestedData $child = null;
    public array $rows = ['a' => ['x' => 2, 'y' => 3], 'b' => ['x' => 7]];
}
function main(): void {
    $o = new NestedData();
    $o->child = new NestedData();
    $copy = $o->rows;
    $sum = 0;
    $b = ['a' => 3, 'z' => 1, 5 => 0];
    for ($i = 0; $i < 4; $i++) {
        $k = ($i & 1) ? 'a' : 'b';
        $o->rows[$k]['x'] = ($o->rows[$k]['y'] ?? 8) + ($i & 3);
        $sum += $o->rows[$k]['x'];
        for ($j = 0; $j < count($o->child->data ?? []); $j++) {
            if ($j === 0) {
                $o->child->data['extra'] = 1;
            }
            $sum += $j;
        }
        $sum += count(array_merge($o->child->data ?? [], $b));
        echo json_encode([$sum, $o->rows]), "\n";
        if ($i === 1) {
            $o->rows['a']['y'] = null;
            $o->rows['b']['y'] = '7';
        } elseif ($i === 2) {
            $o->child = null;
        }
    }
    echo json_encode($copy), "\n";
}
?>
--EXPECT--
[16,{"a":{"x":2,"y":3},"b":{"x":8}}]
[28,{"a":{"x":4,"y":3},"b":{"x":8}}]
[45,{"a":{"x":4,"y":null},"b":{"x":9,"y":"7"}}]
[59,{"a":{"x":11,"y":null},"b":{"x":9,"y":"7"}}]
{"a":{"x":2,"y":3},"b":{"x":7}}
