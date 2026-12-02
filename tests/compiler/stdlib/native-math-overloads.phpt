--TEST--
Native intdiv and round preserve arithmetic boundaries, references and evaluation order
--FILE--
<?php
declare(strict_types=1);
function mathDivide(int $left, int $right): int { return intdiv($left, $right); }
function mathRoundFloat(float $value, int $precision): float { return round($value, $precision); }
function mathRoundInt(int $value, int $precision): float { return round($value, $precision); }
function mathMixedDivide(mixed $left, mixed $right): int { return intdiv($left, $right); }
function mathMixedRound(mixed $value, int $precision): float { return round($value, $precision); }
function mathReferenceDivide(int &$value, int $divisor): int { return intdiv($value, $divisor); }
function mathLeft(): int { global $mathOrder; $mathOrder .= 'L'; return -7; }
function mathRight(): int { global $mathOrder; $mathOrder .= 'R'; return 2; }
function main(): void {
    global $mathOrder;
    var_dump(mathDivide(7, 2), mathDivide(-7, 2), mathDivide(7, -2), mathDivide(-7, -2));
    var_dump(mathDivide(PHP_INT_MIN, 1) === PHP_INT_MIN, mathDivide(PHP_INT_MAX, -1) === -PHP_INT_MAX);
    try { mathDivide(1, 0); } catch (DivisionByZeroError $error) { echo $error->getMessage(), "\n"; }
    try { mathDivide(PHP_INT_MIN, -1); } catch (ArithmeticError $error) { echo $error->getMessage(), "\n"; }
    var_dump(mathRoundFloat(2.675, 2), mathRoundFloat(-2.675, 2), mathRoundInt(123, -1));
    var_dump(mathRoundFloat(1.2345, PHP_INT_MIN), mathRoundFloat(1.2345, PHP_INT_MAX));
    var_dump(mathMixedDivide(7, 2), mathMixedRound(2.675, 2));
    try { mathMixedDivide('7', '2'); } catch (TypeError $error) { echo "mixed intdiv TypeError\n"; }
    try { mathMixedRound('2.675', 2); } catch (TypeError $error) { echo "mixed round TypeError\n"; }
    $reference = 7;
    var_dump(mathReferenceDivide($reference, 2), $reference);
    $mathOrder = '';
    var_dump(mathDivide(mathLeft(), mathRight()));
    echo $mathOrder, "\n";
}
?>
--EXPECT--
int(3)
int(-3)
int(-3)
int(3)
bool(true)
bool(true)
Division by zero
Division of PHP_INT_MIN by -1 is not an integer
float(2.68)
float(-2.68)
float(120)
float(0)
float(1.2345)
int(3)
float(2.68)
mixed intdiv TypeError
mixed round TypeError
int(3)
int(7)
int(-3)
LR
