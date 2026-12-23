--TEST--
Array and property loops preserve sharing, references, magic access and receiver changes
--FILE--
<?php
class RowA {
    public int $x = 0;
    public array $items = [];
}
class RowB {
    public int $other = 50;
    public int $x = 0;
}
class VirtualRow {
    public int $stored = 0;
    public function __set(string $name, mixed $v): void { $this->stored = $v + 10; }
    public function __get(string $name): mixed { return $this->stored + 1; }
}
function main(): void {
    $row = new RowA();
    $row->items = [9, 6];
    $saved = $row->items;
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $row->items[1] = $i;
        $sum += $row->items[1];
    }
    echo $saved[1], '/', $row->items[1], '/', $sum, "\n";
    $alias =& $row->items[1];
    for ($i = 3; $i < 6; $i++) {
        $row->items[1] = $i;
        $sum += $row->items[1];
    }
    echo $alias, '/', $sum, "\n";
    $second = new RowB();
    $virtual = new VirtualRow();
    $rows = [$row, $second, $virtual];
    $x =& $row->x;
    for ($i = 0; $i < 6; $i++) {
        $rows[$i % 3]->x = $i;
        $sum += $rows[$i % 3]->x;
    }
    echo $x, '/', $second->x, '/', $second->other, '/', $virtual->stored, '/', $sum, "\n";
    $other = new RowA();
    $other->items = [10, 20];
    $total = 0;
    for ($j = 1; $j <= 2; $j++) {
        $row->items[1] = $j;
        $total += $other->items[1];
        $other->items[0] = $j;
        $total += $other->items[1];
        $other->items[1] = $j;
        $other->items[1] = 20;
        $total += $other->items[1];
    }
    echo $total, "\n";
}
?>
--EXPECT--
6/2/3
5/15
3/4/50/15/52
120
