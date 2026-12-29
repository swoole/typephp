--TEST--
Reference loops preserve the stopping element, later aliases and live iterator position
--FILE--
<?php
class RefCounter {
    public int $n = 1;
}
function main(): void
{
    $a = [2, 4, 6, 8];
    $snapshot = $a;
    for ($i = 0; $i < 2; ++$i) {
        foreach ($a as &$v) {
            $v += 1;
            if ($v > 5) { break; }
        }
        $v = 20;
        unset($v);
    }
    echo json_encode([$a, $snapshot]), "\n";
    $shared = std::any(2);
    $r = [&$shared, &$shared, 1];
    foreach ($r as &$item) {
        $item += 2;
        if ($item >= 5) { break; }
    }
    $item = 9;
    unset($item);
    echo json_encode([$r, $shared]), "\n";
    $obj = new RefCounter();
    $objs = [$obj, new RefCounter(), $obj];
    for ($j = 0; $j < 3; ++$j) {
        foreach ($objs as &$o) { $o->n += 2; }
        unset($o);
    }
    echo json_encode($objs), "\n";
    $b = [1, 2, 3];
    foreach ($b as &$entry) {
        if ($entry === 1) { unset($b[1]); $b[] = 4; }
        $entry += 1;
    }
    unset($entry);
    echo json_encode($b), "\n";
    $sum = 0;
    $map = ['a' => 3, 1 => 5, '01' => 7];
    $keys = ['a', '01', '1', 'missing'];
    foreach ($keys as $k) { $sum += $map[$k] ?? 2; }
    $nums = [-2, 7, 9];
    for ($index = 0; $index < count($nums); $index++) { $sum += $nums[$index] & 3; }
    echo json_encode([$sum, $k, $index]), "\n";
}
?>
--EXPECT--
[[4,20,20,8],[2,4,6,8]]
[[9,9,1],9]
[{"n":13},{"n":7},{"n":13}]
{"0":2,"2":4,"3":5}
[23,"missing",3]
