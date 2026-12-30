--TEST--
Method projections fall back for overrides and distinguish different argument keys
--FILE--
<?php
class MethodLink {
    public int $v = 4;
    public array $values = ['x' => 5];
    public array $items = [];
    public ?MethodLink $child = null;
    public function byNumber(int $key): int { return $this->values[$key] ?? 2; }
    public function lookup(string $key): int { return $this->values[$key] ?? 7; }
    public function add(int $n): int { return $this->v + $n; }
}
class DifferentLink extends MethodLink {
    public int $calls = 0;
    public function lookup(string $key): int { ++$this->calls; return 22; }
    public function add(int $n): int { ++$this->calls; return $n - 2; }
}
function main(): void {
    $o = new MethodLink();
    $a = new MethodLink();
    $a->child = new MethodLink();
    $b = new MethodLink();
    $b->child = new MethodLink();
    $b->child->values = [];
    $b->v = 8;
    $a->child->values[4] = 3;
    $o->items = [$a, $b];
    $o->child = new MethodLink();
    $different = new DifferentLink();
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        foreach ($o->items as $obj) {
            $sum += $obj->child->lookup('x');
        }
        foreach ($o->items as $obj) {
            $sum += $obj->child->byNumber($obj->v);
        }
        foreach ($o->items as $obj) {
            $sum += $obj->child->add($obj->v);
        }
        $o->items[0]->child->values['x'] = $i + 3;
        $sum += $o->child->add($o->items[0]->child->values['x'] ?? 0);
        $o->items[0]->child->values['x'] = $i + 6;
        $sum += $o->child->add($o->items[0]->child->values['other'] ?? 8);
        echo json_encode([$sum, $obj->v, $different->calls]), "\n";
        if ($i === 1) {
            $o->child = $different;
            $b->child = $different;
        }
    }
}
?>
--EXPECT--
[56,8,0]
[114,8,0]
[171,8,4]
[230,8,8]
