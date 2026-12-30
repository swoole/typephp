--TEST--
Nested property updates and replacements preserve references and shared array snapshots
--FILE--
<?php
class WriteBranch {
    public array $data = ['a' => 2, 'b' => 3, 'c' => 8];
    public array $rows = ['p' => ['a' => 4]];
    public array $nodes = [];
    public ?WriteBranch $child = null;
    public ?int $value = null;
    public static array $counts = ['x' => 1];
}
function main(): void {
    $root = new WriteBranch();
    $a = new WriteBranch();
    $b = new WriteBranch();
    $a->child = $b;
    $b->child = $a;
    $root->child = $a;
    $root->nodes = [$a, $b];
    $b->data['b'] =& $b->data['c'];
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $data = $a->data;
        $rows = $a->rows;
        $root->child->rows['p']['a'] = $i & 3;
        $root->child->data['a']--;
        $root->nodes[$i & 1]->child->data['b'] = $root->child->data['a'] ?? 0;
        $sum += $root->nodes[$i & 1]->child->data['b'];
        $root->nodes[$i & 1]->child->rows['p']['a'] = $i & 1;
        $sum += empty($root->nodes[$i & 1]->child->rows['p']['a']) ? 10 : 3;
        $root->nodes[$i & 1]->child->child->value = $i & 3;
        $sum += $root->nodes[$i & 1]->child->child->value ?? 7;
        WriteBranch::$counts['x'] = $i & 1;
        $sum += (WriteBranch::$counts['x'] ?? 0) + (WriteBranch::$counts['y'] ?? 2);
        $r = array_replace($root->nodes[$i & 1]->child->data ?? [], ['b' => 9, 'new' => 1]);
        $r['c'] = 6;
        echo json_encode([$sum, $r, $data, $rows, $a->data, $b->data, $a->rows, $b->rows]), "\n";
    }
}
?>
--EXPECT--
[13,{"a":2,"b":9,"c":6,"new":1},{"a":2,"b":3,"c":8},{"p":{"a":4}},{"a":1,"b":3,"c":8},{"a":2,"b":6,"c":6},{"p":{"a":0}},{"p":{"a":0}}]
[20,{"a":0,"b":9,"c":6,"new":1},{"a":1,"b":3,"c":8},{"p":{"a":0}},{"a":0,"b":0,"c":8},{"a":2,"b":6,"c":6},{"p":{"a":1}},{"p":{"a":0}}]
[33,{"a":2,"b":9,"c":6,"new":1},{"a":0,"b":0,"c":8},{"p":{"a":1}},{"a":-1,"b":0,"c":8},{"a":2,"b":6,"c":6},{"p":{"a":2}},{"p":{"a":0}}]
[40,{"a":-2,"b":9,"c":6,"new":1},{"a":-1,"b":0,"c":8},{"p":{"a":2}},{"a":-2,"b":-2,"c":8},{"a":2,"b":6,"c":6},{"p":{"a":1}},{"p":{"a":0}}]
