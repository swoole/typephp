--TEST--
Array property consumers preserve references, missing keys, strict matches and snapshots
--FILE--
<?php
class ProbeLeaf {
    public int $value = 5;
    public array $data = ['a' => 1, 'b' => 3];
}
class ProbeHolder {
    public ?ProbeLeaf $child = null;
    public ?int $maybe = null;
    public int $number = -12;
    public string $text = 'ab';
    public array $rows = ['db' => [1 => null, '01' => 7]];
    public array $data = ['a' => 1, 'b' => '1'];
    public array $items = [1, 2, 3, 4];
}
function main(): void {
    $o = new ProbeHolder();
    $o->child = new ProbeLeaf();
    $old = $o->child->data;
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        $k = ($i & 1) ? 'a' : 'b';
        $o->child->data[$k] = ($o->child->data[$k] ?? 0) + ($i & 3);
        $o->child->value = ($i & 1) ? $i : 0;
        $sum += isset($o->child) ? $o->child->value : 99;
        $sum += $o->child?->value ?? $o->number ?? 7;
        $sum += match ($o->data[$k] ?? 0) { 1 => 10, 2, 3 => 20, default => 30 };
        $o->maybe = ($i & 1) ? $i : null;
        $sum += (int)(bool)($o->maybe ?? 0);
        $sum += $o->maybe = $o->maybe ?? ($i & 7);
        $sum += strlen($o->text . '-' . $o->number);
        $n = ($i & 1) ? '1' : '01';
        $sum += array_key_exists($n, $o->rows['db']) ? 1 : 0;
        $sum += (int)($o->rows['db'][$n] ?? 9);
    }
    echo json_encode([$old, $o->child->data, $sum, $o->maybe]), "\n";
    $alias =& $o->maybe;
    $entry =& $o->child->data['a'];
    for ($i = 0; $i < 2; $i++) {
        $o->maybe = ($i & 1) ? $i : null;
        $k = 'a';
        $o->child->data[$k] = ($o->child->data[$k] ?? 0) + 1;
        echo json_encode([$alias, $entry]), "\n";
    }
    for ($i = 0; $i < 2; $i++) {
        $s = array_slice($o->items, $i & 1, 2);
        $r = array_reverse($o->items);
        $keys = array_keys($o->items);
        $total = array_sum($o->items);
        echo json_encode([$s, $r, $keys, $total, array_key_first($o->items), array_key_last($o->items)]), "\n";
        $o->items = ['x' => 2, 5 => 3, 'end' => 1.5];
    }
    $o->items = [11, 12, 13, 14];
    unset($o->items[0], $o->items[3]);
    for ($i = 0; $i < 3; $i++) {
        $first = strlen((string) array_key_first($o->items));
        $last = strlen((string) array_key_last($o->items));
        echo json_encode([$first, $last, array_key_first($o->items), array_key_last($o->items)]), "\n";
        $o->items = ($i & 1) ? [] : [-123 => 'x', 'end!' => 'y'];
    }
}
?>
--EXPECT--
[{"a":1,"b":3},{"a":5,"b":5},156,3]
[null,6]
[1,7]
[[1,2],[4,3,2,1],[0,1,2,3],10,0,3]
[{"0":3,"end":1.5},{"end":1.5,"0":3,"x":2},["x",5,"end"],6.5,"x","end"]
[1,1,1,2]
[4,4,-123,"end!"]
[0,0,null,null]
