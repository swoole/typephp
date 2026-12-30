--TEST--
Indexed child access checks null links, repeated writes, aliases and dynamic separators
--FILE--
<?php
class LeafItem {
    public int $n = 0;
    public ?int $maybe = null;
    public string $text = 'start';
    public array $data = ['a' => 1, 'b' => 2];
}
class BranchItem {
    public ?LeafItem $child = null;
    public string $text = 'a:b';
}
class RootItem {
    public array $items = [];
}
function main(): void {
    $r = new RootItem();
    $a = new BranchItem();
    $b = new BranchItem();
    $a->child = new LeafItem();
    $b->child = new LeafItem();
    $b->child->text = "b\0cd";
    $r->items = [$a, $b];
    $sum = 0;
    $copy = $a->child->data;
    $sep = [':', '-'];
    for ($i = 0; $i < 5; $i++) {
        $k = ($i & 1) ? 'a' : 'z';
        $r->items[$i & 1]->child->data['a'] = $i & 3;
        $sum += $r->items[$i & 1]->child->data[$k] ?? 7;
        $p = array_search($i & 3, $r->items[$i & 1]->child->data ?? [], true);
        $r->items[$i & 1]->child->n = $i & 3;
        $sum += empty($r->items[$i & 1]->child->n) ? 7 : $r->items[$i & 1]->child->n;
        $sum += isset($r->items[$i & 1]->child->maybe) ? $r->items[$i & 1]->child->maybe : 7;
        $r->items[$i & 1]->child->maybe = $i & 3;
        $r->items[0]->child->text = $r->items[$i & 1]->child->text;
        $sum += strlen($r->items[$i & 1]->child->text ?? 'x');
        $parts = explode($sep[$i & 1], $r->items[$i & 1]->text);
        echo json_encode([$p, $sum, $parts, $a->child->text]), "\n";
    }
    for ($i = 0; $i < 4; $i++) {
        $k = ($i & 1) ? 'a' : 'b';
        $r->items[0]->child->data['a'] = $i & 3;
        $sum += $r->items[1]->child->data[$k] ?? 0;
        $r->items[0]->child->data['a'] = $i & 1;
        $sum += $r->items[0]->child->data[$k] ?? 5;
        if ($i === 1) {
            $a->child->data['b'] = '11';
        }
    }
    $a->child = null;
    for ($i = 0; $i < 2; $i++) {
        $k = 'a';
        $sum += $r->items[$i & 1]->child->data[$k] ?? 12;
        $sum += strlen($r->items[$i & 1]->child->text ?? 'fallback');
        $sum += empty($r->items[$i & 1]->child->n) ? 3 : $r->items[$i & 1]->child->n;
    }
    echo json_encode([$sum, $copy]), "\n";
}
?>
--EXPECT--
["a",26,["a","b"],"start"]
["a",39,["a:b"],"b\u0000cd"]
["a",52,["a","b"],"b\u0000cd"]
["a",63,["a:b"],"b\u0000cd"]
["a",83,["a","b"],"b\u0000cd"]
[141,{"a":1,"b":2}]
