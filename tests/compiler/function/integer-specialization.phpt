--TEST--
Checked integer calls preserve mixed values, recursive overflow and reference write-back
--FILE--
<?php
function powerProduct($base, $count) {
    if ($count <= 0) { return 1; }
    return $base * powerProduct($base, $count - 1);
}
function decrementValue(&$value): void { $value -= 2; }
function accumulateValue(&$value): void { $value += 1; }
function main(): void {
    var_dump(powerProduct(3, 4), powerProduct(2.5, 2), powerProduct("3", 3));
    var_dump(is_float(powerProduct(PHP_INT_MAX, 2)));
    $a = 9;
    decrementValue($a);
    var_dump($a);
    $b = PHP_INT_MAX;
    try { accumulateValue($b); } catch (TypeError $error) { echo "overflow\n"; }
    var_dump($b === PHP_INT_MAX);
}
?>
--EXPECT--
int(81)
float(6.25)
int(27)
bool(true)
int(7)
overflow
bool(true)
