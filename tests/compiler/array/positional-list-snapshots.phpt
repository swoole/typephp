--TEST--
Packed destructuring falls back before the first write on aliases and non-scalars
--FILE--
<?php
function unpackRows(array $rows): void {
    $sum = 0;
    foreach ($rows as $row) {
        $a = (array) $row;
        list($x, $y, $z) = $a;
        $sum += $x + $y + $z;
        echo $sum, "\n";
    }
}
function main(): void {
    $r = std::any(4);
    unpackRows([[1, 2, 3], [2, "3", 4], [2, &$r, 8], [1, 3, 5]]);
    $a = [10, 20, 30];
    [$v, $v, $w] = $a;
    echo $v, " ", $w, "\n";
    $a[0] = 7;
    [$p, $q, $r2] = $a;
    echo $p, " ", $q, " ", $r2, "\n";
}
?>
--EXPECT--
6
15
29
38
20 30
7 20 30
