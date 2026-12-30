--TEST--
Indexed path guards preserve references, short circuiting and reentrant getters
--FILE--
<?php
class CheckedNode {
    public array $items = [];
    public array $data = ['a' => 1, 'b' => 2, 'c' => 3];
    public array $keys = ['x' => 0, 5 => 1, 'z' => 2];
    public int $v = 1;
    public ?CheckedNode $child = null;
}
class CheckedMagic {
    public int $calls = 0;
    public CheckedNode $link;
    public function __get(string $name): CheckedNode {
        $this->calls++;
        return $this->link;
    }
}
function main(): void {
    $o = new CheckedNode();
    $a = new CheckedNode();
    $b = new CheckedNode();
    $m = new CheckedMagic();
    $m->link = $a;
    $a->child = $b;
    $o->items = [$a, $m];
    $sum = 0;
    $b->data['a'] =& $b->data['b'];
    for ($i = 0; $i < 4; $i++) {
        $o->items[$i & 1]->child->data['a'] = $i & 3;
        $sum += count($o->items[$i & 1]->child->data ?? []);
        $sum += (($o->items[0]->child->data['a'] ?? 0) > 0) && ($o->items[1]->child->v > 0) ? 1 : 0;
        echo json_encode([$sum, $m->calls, $a->data, $b->data]), "\n";
    }
    for ($i = 0; $i < 4; $i++) {
        for ($j = 0; $j < $i; $j++) {
            $sum += $o->items[$i & 1]->child->data['a'] ?? 0;
        }
        for ($j = 0; $j < 2; $j++) {
            $sum += $o->items[$j]->child->data['a'] ?? 0;
        }
        echo json_encode([$j, $sum, $m->calls]), "\n";
    }
    $o->items = [$a, $b, $a];
    $o->child = $a;
    for ($i = 0; $i < 3; $i++) {
        $b->v = $i * 32 + 1;
        $sum += count(array_unique(array_column($o->items, 'v')));
        $sum += count(array_count_values($o->data ?? []));
        $map = array_combine(array_keys($o->child->keys ?? []), array_values($o->child->data ?? []));
        $o->data['a'] = $i + 1;
        do {
            $o->data['a']--;
            $sum += 1;
        } while (($o->data['a'] ?? 0) > 0);
        echo json_encode([$sum, $map, $o->data]), "\n";
    }
}
?>
--EXPECT--
[3,0,{"a":1,"b":2,"c":3},{"a":0,"b":0,"c":3}]
[6,2,{"a":1,"b":2,"c":3},{"a":0,"b":0,"c":3}]
[10,3,{"a":1,"b":2,"c":3},{"a":2,"b":2,"c":3}]
[14,6,{"a":3,"b":2,"c":3},{"a":2,"b":2,"c":3}]
[2,19,7]
[2,27,9]
[2,36,10]
[2,50,14]
[55,{"x":3,"5":2,"z":3},{"a":0,"b":2,"c":3}]
[62,{"x":3,"5":2,"z":3},{"a":0,"b":2,"c":3}]
[70,{"x":3,"5":2,"z":3},{"a":0,"b":2,"c":3}]
