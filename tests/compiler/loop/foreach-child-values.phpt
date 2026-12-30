--TEST--
Child array projections preserve foreach keys, final values and late fallback
--FILE--
<?php
class ValueNode {
    public array $rows = [];
    public array $data = [];
    public ?ValueNode $child = null;
    public int $n = 3;
}
function main(): void {
    $root = new ValueNode();
    $a = new ValueNode();
    $b = new ValueNode();
    $a->child = $b;
    $b->child = $a;
    $a->n = 7;
    $root->child = $a;
    $root->rows = ['first' => $a, 8 => $b];
    $a->rows = ['p' => ['v' => 1, 3], 2 => ['q' => 6], 'z' => ['v' => '4']];
    $a->data = ['x' => "a\0b", 4 => 'yy', 'q' => -30];
    $sum = 0;
    for ($i = 0; $i < 3; ++$i) {
        foreach ($root->child->rows as $k => $row) {
            $sum += $root->child->rows[$k]['v'] ?? 6;
        }
        foreach ($root->child->rows as $values) {
            $sum += array_sum($values);
        }
        foreach ($root->rows as $index => $obj) {
            $sum += $root->rows[$index]->child->n;
        }
        foreach ($root->child->data as $key => $value) {
            $sum += strlen((string)($root->child->data[$key] ?? '')) + strlen((string)$value);
        }
        echo json_encode([$sum, $k, $row, $values, $index, $obj->n, $key, $value]), "\n";
        if ($i === 0) {
            $a->rows = [['v' => 7], [], ['v' => 2]];
            $a->data = ['q' => 5, 's' => null];
        } else {
            $a->rows = [];
            $a->data = [];
            $root->rows = [];
        }
    }
}
?>
--EXPECT--
[51,"z",{"v":"4"},{"v":"4"},8,3,"q",-30]
[87,2,{"v":2},{"v":2},8,3,"s",null]
[87,2,{"v":2},{"v":2},8,3,"s",null]
