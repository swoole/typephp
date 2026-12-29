--TEST--
Counter expressions preserve order, repeated slots, aliases and overflow
--FILE--
<?php
function main(): void {
    $a = [2, 4];
    $backup = $a;
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $k = $i & 1;
        $j = ($i >> 1) & 1;
        $sum += ++$a[$k] + $a[$j]++ + --$a[$k] + $a[$j]--;
        echo json_encode([$sum, $a]), "\n";
    }
    echo json_encode($backup), "\n";
    $n = std::any(2);
    $alias = [&$n, &$n];
    for ($i = 0; $i < 2; ++$i) {
        $k = $i & 1;
        $sum += ++$alias[$k] + $alias[$k]++;
        echo $sum, " ", $n, "\n";
    }
    $values = [1, PHP_INT_MAX];
    for ($i = 0; $i < 2; ++$i) {
        $previous = $values[$i]++;
        echo gettype($previous), " ", gettype($values[$i]), "\n";
    }
}
?>
--EXPECT--
[12,[2,4]]
[26,[2,4]]
[40,[2,4]]
[60,[2,4]]
[2,4]
66 4
76 6
integer integer
integer double
