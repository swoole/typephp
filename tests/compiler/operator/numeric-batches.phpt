--TEST--
Numeric loops preserve mixed operands, signed shifts, overflow and builtin errors
--FILE--
<?php
declare(strict_types=1);

function numericResults(array $values): void
{
    foreach ($values as $v) {
        echo json_encode([
            $v & 15, $v | 2, $v ^ 7, $v >> 2, $v << 1,
            $v % 7, $v <=> 0, $v > 0 ? $v : 0, -$v, $v * $v,
            min(20, max(0, $v)), max(min($v, 12), 1),
        ]), "\n";
        try {
            echo intdiv($v, 3), "\n";
        } catch (TypeError $e) {
            echo get_class($e), "\n";
        }
    }
}

function numericTotals(array $values): void
{
    $sum = 0;
    foreach ($values as $v) {
        $sum += $v & 15;
        $sum += $v >> 2;
        $sum += $v << 1;
        $sum += $v <=> 0;
        $sum += $v > 0 ? $v : 0;
        $sum += min(20, max(0, $v));
        $sum += $v % 7;
        echo $sum, "\n";
    }
}

function boundaries(array $values): void
{
    foreach ($values as $v) {
        $high = PHP_INT_MAX >> 2;
        $third = intdiv(PHP_INT_MAX, 3);
        var_dump(is_float(-$v), is_float($v * $v), $v << 1);
        var_dump(($v >> 2) === ($v < 0 ? ~$high : $high));
        var_dump(intdiv($v, 3) === ($v < 0 ? -$third : $third));
    }
}

function errors(array $values): void
{
    foreach ($values as $v) {
        try {
            var_dump($v & 15);
        } catch (TypeError $e) {
            echo "invalid mask\n";
        }
        try {
            var_dump(intdiv($v, 0));
        } catch (Throwable $e) {
            echo get_class($e), "\n";
        }
    }
}

function exerciseNumbers(mixed $ref): void
{
    $values = [0, 19, -13, '8', 4.0, false, &$ref];
    numericResults($values);
    numericTotals($values);
    boundaries([PHP_INT_MIN, PHP_INT_MAX]);
    errors([7, [], 'bad']);
}

function main(): void
{
    exerciseNumbers(-2);
}
?>
--EXPECT--
[0,2,7,0,0,0,0,0,0,0,0,1]
0
[3,19,20,4,38,5,1,19,-19,361,19,12]
6
[3,-13,-12,-4,-26,-6,-1,0,13,169,0,1]
-4
[8,10,15,2,16,1,1,"8",-8,64,"8","8"]
TypeError
[4,6,3,1,8,4,1,4,-4,16,4,4]
TypeError
[0,2,7,0,0,0,0,0,0,0,0,1]
TypeError
[14,-2,-7,-1,-4,-2,-1,0,2,4,0,1]
0
0
89
55
99
125
125
131
bool(true)
bool(true)
int(0)
bool(true)
bool(true)
bool(false)
bool(true)
int(-2)
bool(true)
bool(true)
int(7)
DivisionByZeroError
invalid mask
TypeError
invalid mask
TypeError
