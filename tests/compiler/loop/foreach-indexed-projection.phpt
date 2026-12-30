--TEST--
Foreach projection preserves bindings and restarts safely after a late type mismatch
--FILE--
<?php
class ProjectList {
    public array $nested = ['p' => ['a' => 2, 5 => 3], 9 => ['a' => 7]];
    public array $items = [];
}
class ProjectLink {
    public ?ProjectLink $child = null;
    public int $v = 3;
    public array $data = ['a' => 5];
}
function main(): void {
    $o = new ProjectList();
    $x = new ProjectLink();
    $y = new ProjectLink();
    $x->child = new ProjectLink();
    $y->child = new ProjectLink();
    $y->child->v = 9;
    $o->items = [$x, $y];
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        foreach ($o->nested['p'] as $k => $v) {
            $sum += ($o->nested['p'][$k] ?? 0) + $v;
        }
        foreach ($o->nested as $g => $row) {
            $sum += $o->nested[$g]['a'] ?? 0;
        }
        foreach ($o->items as $obj) {
            $sum += $obj->child->v;
        }
        foreach ($o->items as $item) {
            $sum += $item->child->data['a'] ?? 0;
        }
        echo json_encode([$k, $v, $g, $row, $obj === $y, $item === $y, $sum]), "\n";
        if ($i === 0) {
            $o->nested['p'][5] = '8';
            $o->nested[9]['a'] = '11';
            $y->child->data['a'] = '12';
        } elseif ($i === 1) {
            $o->nested['p'] = [];
            $o->items = [];
        } else {
            $o->nested['p'] = [0, 1, 2];
            unset($o->nested['p'][1]);
        }
    }
}
?>
--EXPECT--
[5,3,9,{"a":7},true,true,41]
[5,"8",9,{"a":"11"},true,true,103]
[5,"8",9,{"a":"11"},true,true,114]
[2,2,9,{"a":"11"},true,true,129]
