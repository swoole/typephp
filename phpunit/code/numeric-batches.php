<?php
declare(strict_types=1);

function numericLoop(array $values): int
{
    $sum = 0;
    foreach ($values as $v) {
        $sum += $v << 1;
        $sum += $v ^ 7;
        $sum += -$v;
        $sum += $v * $v;
        $sum += $v <=> 0;
        $sum += $v > 0 ? $v : 0;
        $sum += min(20, max(0, $v));
        $sum += intdiv($v, 3);
    }
    return $sum;
}

function dynamicLoop(array $values, int $limit, int $bits): int
{
    $sum = 0;
    foreach ($values as $v) {
        $sum += $v << $bits;
        $sum += $v >> 64;
        $sum += max($limit, $v);
        $sum += intdiv($v, $limit);
    }
    return $sum;
}
