--TEST--
Integer arguments to mixed arithmetic functions preserve binding, overflow and evaluation order
--FILE--
<?php
function total($first, $second) { return $first + $second; }
function reversed($first, $second = 9) { return $second - $first; }
function squareValue($value) { return $value * $value; }
function mark(string $label, int $n): int {
    echo $label;
    return $n;
}
function check(int $lo, int $hi): void {
    var_dump(is_float(total($hi, 1)), is_float(reversed(1, $lo)), is_float(squareValue($hi)));
    var_dump(reversed(second: $hi, first: $hi), reversed(second: 3, first: 7));
    var_dump(reversed(3), total('4', 2), squareValue(9));
    var_dump(reversed(second: mark('b', 7), first: mark('a', 3)));
}
function main(): void { check(PHP_INT_MIN, PHP_INT_MAX); }
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
int(0)
int(-4)
int(6)
int(6)
int(81)
baint(4)
