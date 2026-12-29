--TEST--
Array shift, sort and counter wrappers preserve keys, cursors and copies
--FILE--
<?php
class QueueHolder {
    public array $items = ['a' => 5, 9 => 7, 'b' => 3, 6 => 1];
    public static array $counts = [];
}
function takeHead(array &$queue): int { return (int) array_shift($queue); }
function sortValues(array &$values): void { sort($values); }
function countKey(array &$counts, string $key): void {
    $counts[$key] = ($counts[$key] ?? 1) + 2;
}
function main(): void {
    $o = new QueueHolder();
    for ($i = 0; $i < 3; ++$i) {
        echo takeHead($o->items), ' ', json_encode($o->items), ' ', key($o->items), "\n";
        $o->items[] = $i;
        countKey(QueueHolder::$counts, $i ? '02' : '2');
    }
    echo json_encode(QueueHolder::$counts), "\n";
    $o->items = ['b' => 5, 4 => -2, 'a' => 5, 0 => 0];
    $snapshot = $o->items;
    sortValues($o->items);
    echo json_encode($o->items), ' ', json_encode($snapshot), "\n";
    $o->items = ['b' => '77', 'a' => 1];
    sortValues($o->items);
    echo json_encode($o->items), "\n";
    echo takeHead($o->items), ' ', takeHead($o->items), ' ', takeHead($o->items), "\n";
    $o->items = [1, 2, 3, 4];
    unset($o->items[1]);
    echo takeHead($o->items), ' ', json_encode($o->items), "\n";
}
?>
--EXPECT--
5 {"0":7,"b":3,"1":1} 0
7 {"b":3,"0":1,"1":0} b
3 [1,0,1] 0
{"2":3,"02":5}
[-2,0,5,5] {"b":5,"4":-2,"a":5,"0":0}
[1,"77"]
1 77 0
1 [3,4]
