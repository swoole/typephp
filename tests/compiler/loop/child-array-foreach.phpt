--TEST--
Child property folds retain final foreach bindings across empty rows and late type changes
--FILE--
<?php
class FoldBranch {
    public array $data = [];
    public array $rows = [];
    public ?FoldBranch $child = null;
    public int $value = 3;
}
function main(): void {
    $root = new FoldBranch();
    $a = new FoldBranch();
    $b = new FoldBranch();
    $a->child = $b;
    $b->child = $a;
    $a->value = 7;
    $a->data = ['a' => 2, 8 => 4, 'c' => 9];
    $b->data = ['p' => 5, 'q' => '6'];
    $a->rows = [['a' => 2], [3, 4], []];
    $b->rows = [[8, 2], [5, '1']];
    $root->rows = [$a, $b, $a];
    $sum = 0;
    for ($i = 0; $i < 3; ++$i) {
        $root->child = $i === 0 ? $a : $b;
        foreach ($root->child->data as $key => $value) {
            $sum += ($root->child->data[$key] ?? 0) + $value;
        }
        foreach ($root->child->rows as $row) {
            foreach ($row as $item) {
                $sum += $item;
            }
        }
        foreach ($root->rows as $node) {
            $sum += $node->child->child->value;
        }
        echo json_encode([$sum, $key, $value, $row, $item, $node->value]), "\n";
        if ($i === 1) {
            $b->data = [];
            $b->rows = [];
        }
    }
}
?>
--EXPECT--
[56,"c",9,[],4,7]
[111,"q","6",[5,"1"],"1",7]
[128,"q","6",[5,"1"],"1",7]
