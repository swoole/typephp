--TEST--
Integer comparisons keep strict identity and distinguish constant strings from dynamic values
--FILE--
<?php
function compare_local(int $n, mixed $value, bool $change): void {
    $text = '+0012';
    echo (int) ($n === $value), (int) ($value !== $n), (int) ($text == $n), (int) ($n != '0012');
    if ($change) {
        $text = '7';
    }
    echo (int) ($text == $n), (int) ($n == '12.0'), (int) ($n == '12x'), "\n";
}
function main(): void {
    compare_local(12, '12', false);
    compare_local(12, 12, true);
    compare_local(7, 7.0, true);
    for ($i = 0; $i < 4; ++$i) {
        $v = $i % 2 ? '3' : $i;
        $w = $i % 2 ? $i : '2';
        echo (int) ($v === $i), (int) ($i === $w), '/', $v, '/', $w, "\n";
    }
}
?>
--EXPECT--
0110110
1010010
0101100
10/0/2
01/3/1
10/2/2
01/3/3
