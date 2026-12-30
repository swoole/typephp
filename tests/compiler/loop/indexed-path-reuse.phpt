--TEST--
Indexed property access follows replaced receivers, missing keys, nulls and shared arrays
--FILE--
<?php
class PathLeaf {
    public array $data = ['a' => 3, 'b' => 4, 'nil' => null];
    public array $nested = ['p' => ['a' => 2], 'q' => ['a' => 3]];
    public int $v = 1;
    public function calc(int $n): int { return $this->v + $n; }
}
class PathOther {
    public int $v = 15;
    public array $data = ['z' => 2, 'b' => 5];
    public array $nested = ['p' => ['a' => 7], 'q' => ['a' => 8]];
    public function calc(int $n): int { return $this->v - $n; }
}
class PathRoot {
    public array $items = [];
    public static ?PathLeaf $current = null;
}
class PathBranch {
    public object $child;
}
function main(): void {
    $o = new PathRoot();
    $a = new PathBranch();
    $b = new PathBranch();
    $leaf = new PathLeaf();
    $a->child = $leaf;
    $b->child = new PathOther();
    $o->items = [$a, $b];
    $snapshot = $leaf->data;
    $nested = $leaf->nested;
    $sum = 0;
    for ($i = 0; $i < 6; $i++) {
        $g = ($i & 1) ? 'p' : 'q';
        $k = ($i & 2) ? 'nil' : 'z';
        $o->items[$i & 1]->child->data['a'] = $i & 7;
        $sum += count($o->items[$i & 1]->child->data ?? []);
        $sum += array_key_exists($k, $o->items[$i & 1]->child->data ?? []) ? 1 : 0;
        $o->items[$i & 1]->child->data['a'] = $i & 3;
        $sum += ($o->items[$i & 1]->child->data['a'] ?? 7) + ($o->items[$i & 1]->child->data['b'] ?? 11);
        $o->items[$i & 1]->child->nested[$g]['a'] = $i & 3;
        $sum += array_sum($o->items[$i & 1]->child->nested[$g] ?? []);
        $sum += $o->items[$i & 1]->child->calc($o->items[$i & 1]->child->data['a'] ?? 1);
        $o->items[$i & 1]->child->v += $o->items[$i & 1]->child->data['a'] ?? 0;
        $sum += ($o->items[$i & 1]->child->v ?? 0) > 8 ? $o->items[$i & 1]->child->v : 1;
        if ($i === 2) {
            $a->child = new PathOther();
            $b->child = new PathLeaf();
        }
        echo $sum, "\n";
    }
    PathRoot::$current = $leaf;
    for ($i = 0; $i < 5; $i++) {
        PathRoot::$current->data['a'] = $i & 3;
        $sum += PathRoot::$current->data['a'] ?? 10;
        if ($i === 1) {
            PathRoot::$current = new PathLeaf();
        }
    }
    echo json_encode([$sum, $snapshot, $leaf->data, $nested, $leaf->nested]), "\n";
}
?>
--EXPECT--
9
50
66
85
124
139
[145,{"a":3,"b":4,"nil":null},{"a":1,"b":4,"nil":null},{"p":{"a":2},"q":{"a":3}},{"p":{"a":2},"q":{"a":2}}]
