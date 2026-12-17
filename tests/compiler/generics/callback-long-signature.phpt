--TEST--
Packed closure signature boundary and the exact fallback for longer signatures
--FILE--
<?php
function main(): void
{
    $a15 = [fn(int $n0, int $n1, int $n2, int $n3, int $n4, int $n5, int $n6, int $n7, int $n8, int $n9, int $n10, int $n11, int $n12, int $n13, int $n14): int => $n14];
    $f15 = $a15[0]->toStdFunc<(int, int, int, int, int, int, int, int, int, int, int, int, int, int, int): int>();
    var_dump($f15(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15));
    try {
        $bad15 = $a15[0]->toStdFunc<(int, int, int, int, int, int, int, int, int, int, int, int, int, int, string): int>();
    } catch (TypeError $e) {
        echo "rejected 15\n";
    }
    $a16 = [fn(int $n0, int $n1, int $n2, int $n3, int $n4, int $n5, int $n6, int $n7, int $n8, int $n9, int $n10, int $n11, int $n12, int $n13, int $n14, int $n15): int => $n15];
    $f16 = $a16[0]->toStdFunc<(int, int, int, int, int, int, int, int, int, int, int, int, int, int, int, int): int>();
    var_dump($f16(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16));
    try {
        $bad16 = $a16[0]->toStdFunc<(int, int, int, int, int, int, int, int, int, int, int, int, int, int, int, string): int>();
    } catch (TypeError $e) {
        echo "rejected 16\n";
    }
}
?>
--EXPECT--
int(15)
rejected 15
int(16)
rejected 16
