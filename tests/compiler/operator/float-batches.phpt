--TEST--
Floating point reductions preserve mixed values, rounding, exceptional inputs and lazy evaluation
--FILE--
<?php
declare(strict_types=1);

function reduceValues(array $values, mixed $weight): void
{
    $sum = 0.0;
    foreach ($values as $v) {
        $sum += $v * 1.5 + 0.25;
        $sum += $v / 2;
        $sum += $v * $v;
        $sum += $v ** 2;
        $sum += -$v;
        $sum += $v > 1.0 ? $v : 0.0;
        $sum += $v * $weight;
        $sum += ($v > 1.0 ? 1 : 3) / 2.0;
    }
    echo $sum, "\n";
}

function checkMath(array $values): void
{
    foreach ($values as $v) {
        echo json_encode([floor($v), ceil($v), round($v), round($v, 2),
            round($v, 0, PHP_ROUND_HALF_EVEN), min(2.0, max(0.0, $v)),
            is_int(max(1.0, $v)), is_finite($v), is_nan(sqrt($v))]), "\n";
    }
}

function specialValues(array $values): void
{
    foreach ($values as $v) {
        $frameless = PHP_VERSION_ID >= 80400;
        echo json_encode([is_finite($v), is_nan(sqrt($v)), is_nan(log($v)), $v > 0.0,
            is_nan(min($v, 0.0)) === (!$frameless && is_nan($v)),
            is_nan(max(0.0, $v)) === ($frameless && is_nan($v))]), "\n";
        if ($v == 0.0) {
            $zeros = json_encode([min($v, 0.0), min(0.0, $v), max($v, 0.0), max(0.0, $v)]);
            $expected = $frameless ? '[0,-0,-0,0]' : '[-0,0,-0,0]';
            echo $zeros === (fdiv(1.0, $v) < 0.0 ? $expected : '[0,0,0,0]') ? "zeros ok\n" : "wrong zeros\n";
        }
    }
}

function referencedValue(mixed $x): void
{
    reduceValues([1.5, 2, '3.5', &$x, -0.5], 2.0);
}

function main(): void
{
    referencedValue(3.25);
    reduceValues([1.5, -1.0], '2');
    checkMath([2, -1.005, 1.005, 2.5, -2.5, 0.0, 3.75]);
    specialValues([0.0, -0.0, INF, -INF, NAN]);
    try {
        checkMath(['2.5']);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
102.875
12
[2,2,2,2,2,2,true,true,false]
[-2,-1,-1,-1.01,-1,0,false,true,true]
[1,2,1,1.01,1,1.005,false,true,false]
[2,3,3,2.5,2,2,false,true,false]
[-3,-2,-3,-2.5,-2,0,false,true,true]
[0,0,0,0,0,0,false,true,false]
[3,4,4,3.75,4,2,false,true,false]
[true,false,false,false,true,true]
zeros ok
[true,false,false,false,true,true]
zeros ok
[false,false,false,true,true,true]
[false,true,true,false,true,true]
[false,true,true,false,true,true]
type error
