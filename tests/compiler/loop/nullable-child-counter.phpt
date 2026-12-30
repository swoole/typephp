--TEST--
Nullable child counters respect short circuiting, decrement and switch dispatch
--FILE--
<?php
class CounterBranch {
    public ?int $n = null;
    public ?CounterBranch $child = null;
    public array $items = [];
    public string $text = "x\0y";
}
function main(): void {
    $root = new CounterBranch();
    $a = new CounterBranch();
    $b = new CounterBranch();
    $a->child = $b;
    $b->child = $a;
    $root->child = $a;
    $root->items = [$a, $b];
    $total = 0;
    for ($i = 0; $i < 4; ++$i) {
        while (isset($root->child->n) && ($root->child->n ?? 5) > 0) {
            $total += $root->child->n;
            $root->child->n--;
        }
        $root->items[$i & 1]->child->n = ($i & 3) + 1;
        do {
            $root->items[$i & 1]->child->n--;
            ++$total;
        } while (($root->items[$i & 1]->child->n ?? 0) > 0);
        $root->child->n = $i & 3;
        switch ($root->items[$i & 1]->child->n ?? 6) {
            case 0: $total += 9; break;
            case 1: $total += 8; break;
            default: $total += 7;
        }
        $total += strlen(str_pad($root->items[$i & 1]->child->text ?? '', 5, '.', STR_PAD_RIGHT));
        echo json_encode([$total, $a->n, $b->n]), "\n";
    }
}
?>
--EXPECT--
[15,0,0]
[30,1,0]
[48,2,0]
[67,3,0]
