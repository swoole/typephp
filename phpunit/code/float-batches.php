<?php
declare(strict_types=1);

function floatLoop(array $values): float
{
    $sum = 0.0;
    foreach ($values as $v) {
        $sum += $v * 1.5 + 0.25;
        $sum += $v / 2;
        $sum += $v > 1.0 ? $v : 0.0;
        $sum += min(20.0, max(0.0, $v));
        $sum += floor($v);
        $sum += round($v, 2);
    }
    return $sum;
}

function dynamicFloatLoop(array $values, int $precision, mixed $divisor): float
{
    $sum = 0.0;
    foreach ($values as $v) {
        $sum += $v / $divisor;
        $sum += $v * $values[0];
        $sum += min(20.0, max(0, $v));
        $sum += floor($values[0]);
        $sum += round($v, $precision);
        $sum += round($v, 2, PHP_ROUND_HALF_EVEN);
    }
    return $sum;
}
