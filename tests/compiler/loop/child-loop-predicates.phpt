--TEST--
Child counters preserve short circuiting, nested COW and numeric keys
--FILE--
<?php
class CounterGroup {
    public array $rows = [2 => ['n' => 0], 'g' => ['n' => 3]];
    public ?CounterGroup $child = null;
    public array $items = [];
    public ?int $n = null;
}
function main(): void {
    $o = new CounterGroup();
    $o->child = new CounterGroup();
    $o->items = [$o];
    $sum = 0;
    for ($i = 0; $i < 6; ++$i) {
        $g = $i & 1 ? '2' : 'g';
        $key = $i & 2 ? 'missing' : 'n';
        $o->child->rows[$g]['n'] = $i + 1;
        $old = $o->child->rows;
        for ($j = 0; isset($o->child->rows[$g]['n']) && $j < ($o->child->rows[$g]['n'] ?? 8); ++$j) {
            $sum += $j;
        }
        $sum += isset($o->items[0]->child->rows[$g][$key]) && ($o->items[0]->child->rows[$g][$key] ?? 7) >= 2 ? 9 : 2;
        do {
            $o->child->rows[$g]['n']--;
        } while (($o->child->rows[$g]['n'] ?? 0) > 0);
        $sum += $o->items[0]->child->n ?: ($o->child->rows[$g]['n'] ?? 1);
        $o->child->n = $i - 2;
        echo json_encode([$sum, $j, $old, $o->child->rows]), "\n";
    }
}
?>
--EXPECT--
[2,1,{"2":{"n":0},"g":{"n":1}},{"2":{"n":0},"g":{"n":0}}]
[10,2,{"2":{"n":2},"g":{"n":0}},{"2":{"n":0},"g":{"n":0}}]
[14,3,{"2":{"n":0},"g":{"n":3}},{"2":{"n":0},"g":{"n":0}}]
[22,4,{"2":{"n":4},"g":{"n":0}},{"2":{"n":0},"g":{"n":0}}]
[42,5,{"2":{"n":0},"g":{"n":5}},{"2":{"n":0},"g":{"n":0}}]
[68,6,{"2":{"n":6},"g":{"n":0}},{"2":{"n":0},"g":{"n":0}}]
