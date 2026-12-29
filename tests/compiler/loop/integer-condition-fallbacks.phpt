--TEST--
Integer conditions preserve lazy defaults, overflow and multi-level breaks
--FILE--
<?php
class CounterChild {
    public int $n = 3;
    public array $rows = ['a' => -2, 'b' => 0, 'c' => null];
}
class CounterOwner {
    public ?CounterChild $child = null;
    public static int $calls = 0;
}
function fallbackNumber(): int {
    ++CounterOwner::$calls;
    return 4;
}
function main(): void {
    $sum = 0;
    $o = new CounterOwner();
    $data = ['a' => -3, 'b' => 4, 'c' => -2.5];
    for ($i = 0; $i < 4; ++$i) {
        if ($i === 1) {
            $o->child = new CounterChild();
        }
        $sum += $o->child?->n ?? fallbackNumber();
        $k = $i ? 'a' : 'z';
        $sum += abs($data[$k] ?? 7);
    }
    echo $sum, ' ', CounterOwner::$calls, "\n";
    foreach (['a', 'b', 'c', 'missing'] as $key) {
        $sum += empty($o->child->rows[$key]) ? 9 : $o->child->rows[$key];
    }
    echo $sum, "\n";
    $rows = [2, '3', 4, 0, 8];
    $j = 0;
    while (($rows[$j] ?? 0) > 0) {
        $sum += $rows[$j];
        $j++;
    }
    echo $sum, ' ', $j, "\n";
    $rows = [1, '3', PHP_INT_MAX];
    for ($r = 0; $r < 3; ++$r) {
        for ($c = 0; $c < 2; ++$c) {
            if ($rows[$r] + $c > ($j & 1) + 5) {
                break 2;
            }
            $sum += 1;
        }
    }
    echo $sum, ' ', $r, ' ', $c, "\n";
}
?>
--EXPECT--
29 1
54
63 3
67 2 0
