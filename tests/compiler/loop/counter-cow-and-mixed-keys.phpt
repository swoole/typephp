--TEST--
Integer updates preserve nested snapshots, mixed keys and referenced slots
--FILE--
<?php
function changeCopy(array $a, int $d): array {
    $a['n'] = ($a['n'] ?? 3) + $d;
    return $a;
}
function main(): void {
    $a = ['n' => 5, 'group' => ['n' => 9]];
    $copy = $a;
    $copy['group']['n'] -= 3;
    $r = changeCopy($a, 4);
    echo json_encode([$a, $copy, $r]), "\n";
    $values = ['n' => 4, '02' => 3, 2 => 8];
    $sum = 0;
    foreach (['n', '02', 2, '2', -1, 'z'] as $key) {
        $values[$key] = ($values[$key] ?? 3) + ($sum & 3);
        $sum += $values[$key];
        $values[$key] = $sum & 15;
        $sum += $values[$key];
    }
    echo $sum, ' ', json_encode($values), "\n";
    $x =& $a['group']['n'];
    $other = $a;
    $other['group']['n'] += 5;
    echo $x, ' ', $a['group']['n'], ' ', $other['group']['n'], "\n";
    $a['group']['n'] = PHP_INT_MAX;
    $a['group']['n'] += 1;
    var_dump(is_float($x));
    $map = ['a' => 2, 'b' => '2', 5 => true, 'c' => 3];
    for ($i = 1; $i <= 2; ++$i) {
        echo json_encode(array_keys($map, $i)), ' ', json_encode(array_keys($map, $i, true)), "\n";
    }
}
?>
--EXPECT--
[{"n":5,"group":{"n":9}},{"n":5,"group":{"n":6}},{"n":9,"group":{"n":9}}]
54 {"n":4,"02":11,"2":0,"-1":3,"z":11}
14 14 14
bool(true)
[5] []
["a","b",5] ["a"]
