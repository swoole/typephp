--TEST--
Dynamic child offsets distinguish numeric keys, other keys and adjacent reads after a nested write
--FILE--
<?php
class OffsetBranch {
    public static array $lookup = ['a' => 1, 'b' => 3];
    public array $data = [];
    public array $rows = ['p' => ['a' => 2, 'b' => 4], 'q' => ['a' => 7, 'b' => 1]];
    public array $items = [];
    public ?OffsetBranch $child = null;
}
function main(): void {
    $root = new OffsetBranch();
    $a = new OffsetBranch();
    $b = new OffsetBranch();
    $a->child = $b;
    $b->child = $a;
    $root->child = $b;
    $root->items = [$a, $b];
    $sum = 0;
    for ($i = 0; $i < 6; ++$i) {
        $k = ($i & 2) ? '2' : 'a';
        $other = ($i & 1) ? 'a' : 'b';
        $g = ($i & 2) ? 'p' : 'q';
        $old = $b->data;
        $root->items[$i & 1]->child->data[$k] = $i & 3;
        $sum += $root->items[$i & 1]->child->data[$other] ?? 7;
        $root->items[$i & 1]->child->data[$k] = $i & 7;
        $sum += empty($root->items[$i & 1]->child->data[$k]) ? 3 : 1;
        $root->data['a'] = OffsetBranch::$lookup[$other] ?? 0;
        $sum += $root->data['a'];
        $root->child->rows[$g]['a'] = ($root->rows[$g]['b'] ?? 0) + ($root->items[$i & 1]->child->data['a'] ?? 0);
        $sum += $root->child->rows[$g]['a'];
        $sum += $root->rows[$g]['a'] ?: ($root->child->data['a'] ?? 5);
        echo json_encode([$sum, $old, $a->data, $b->data, $b->rows[$g]]), "\n";
    }
}
?>
--EXPECT--
[21,[],[],{"a":0},{"a":1,"b":1}]
[33,{"a":0},{"a":1},{"a":0},{"a":2,"b":1}]
[50,{"a":0},{"a":1},{"a":0,"2":2},{"a":4,"b":4}]
[60,{"a":0,"2":2},{"a":1,"2":3},{"a":0,"2":2},{"a":5,"b":4}]
[83,{"a":0,"2":2},{"a":1,"2":3},{"a":4,"2":2},{"a":5,"b":1}]
[99,{"a":4,"2":2},{"a":5,"2":3},{"a":4,"2":2},{"a":6,"b":1}]
