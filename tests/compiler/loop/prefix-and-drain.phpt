--TEST--
Bounded sums and array_pop loops preserve the stopping index, nulls and the next append key
--FILE--
<?php
function main(): void {
    $sum = 0;
    for ($n = 0; $n < 3; $n++) {
        $a = [2, 3, 0, 4];
        $a[2] = $n;
        for ($i = 0; $i < count($a) && $a[$i] > 0; $i++) {
            $sum += $a[$i];
        }
        echo $i, ' ', $sum, "\n";
        while (($v = array_pop($a)) !== null) {
            $sum += $v;
        }
        $a[] = 9;
        echo json_encode([$v, $sum, $a]), "\n";
        $a = [1, null, 3];
        $copy = $a;
        while (($v = array_pop($a)) !== null) {
            $sum += $v;
        }
        echo json_encode([$a, $copy, $v, $sum]), "\n";
        $a = [1, 2, 3];
        unset($a[2]);
        while (($v = array_pop($a)) !== null) {
            $sum += $v;
        }
        $a[] = 8;
        echo json_encode($a), "\n";
    }
    $row = ['a' => 5, 'b' => null, 'c' => '6'];
    foreach (['a', 'b', 'c', 'missing'] as $name) {
        $key = (string) $name;
        $sum += isset($row[$key]) ? ($row[$key] + 1) : ($row['d'] ?? 3);
    }
    echo $sum, "\n";
}
?>
--EXPECT--
2 5
[null,14,[9]]
[[1],[1,null,3],null,17]
{"3":8}
4 30
[null,40,[9]]
[[1],[1,null,3],null,43]
{"3":8}
4 57
[null,68,[9]]
[[1],[1,null,3],null,71]
{"3":8}
93
