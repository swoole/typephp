--TEST--
Integer foreach reductions resume at holes, non-integers, aliases and overflow
--FILE--
<?php
function reduceValues(array $a): void {
    $sum = 0;
    foreach ($a as $key => $value) { $sum += $value; }
    echo $sum, " ", $key, " ", $value, "\n";
}
function main(): void {
    reduceValues([2, 4, 8]);
    reduceValues([2, 4, "8", 16]);
    reduceValues([1, 2, 4 => 8]);
    reduceValues(["a" => 1, "b" => 2]);
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        return str_contains($message, "not representable as an int");
    });
    reduceValues([PHP_INT_MAX, 1]);
    restore_error_handler();
    $rows = [1, 2, 3];
    for ($n = 0; $n < 3; ++$n) {
        foreach ($rows as &$ref) { $ref += 1; }
    }
    $ref = 10;
    reduceValues($rows);
    $sum = 0;
    foreach ([4, 5] as $same => $same) { $sum += $same; }
    echo $sum, " ", $same, "\n";
}
?>
--EXPECT--
14 2 8
30 3 16
11 4 8
3 b 2
-9223372036854775808 1 1
19 2 10
9 5
