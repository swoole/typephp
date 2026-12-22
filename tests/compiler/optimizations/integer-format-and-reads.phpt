--TEST--
Integer formatting, comparison at signed limits and lengths of flipped and referenced array values
--FILE--
<?php
function showInteger(int $n): void {
    echo number_format($n), "\n";
    echo number_format($n, 2), "\n";
    echo number_format($n, 1, ':'), "\n";
    echo number_format($n, 1, '::', '_'), "\n";
    echo number_format($n, -2), "\n";
}
function compareValues(int $a, int $b): void {
    echo $a <=> $b, '/', $b <=> $a, '/', $b <=> $b, "\n";
}
function lengths(array $a, string $key): void {
    echo strlen($a[$key]), '/', strlen($a[2]), "\n";
}
function main(): void {
    showInteger(9007199254740993);
    compareValues(PHP_INT_MIN, PHP_INT_MAX);
    $text = std::any();
    $text = "A\0B";
    $a = [2 => &$text];
    lengths($a, '2');
    $text = 'Q';
    lengths($a, '2');
    lengths(array_flip(['first' => 2, 'second' => 2, 'last' => 7]), '7');
}
?>
--EXPECT--
9,007,199,254,740,993
9,007,199,254,740,993.00
9,007,199,254,740,993:0
9_007_199_254_740_993::0
9,007,199,254,741,000
-1/1/0
3/3
1/1
4/6
