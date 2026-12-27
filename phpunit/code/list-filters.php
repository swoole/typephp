<?php
declare(strict_types=1);

function mixedFilters(array $items): int
{
    $sum = 0;
    foreach ($items as $v) {
        if (isset($v) && $v !== '') { ++$sum; }
    }
    foreach ($items as $v) {
        if (is_string($v) || !empty($v)) { ++$sum; }
    }
    foreach ($items as $v) {
        if (!in_array($v, [false, 0, 'x'], true)) { $sum++; }
    }
    return $sum;
}

function ordinaryFilters(array $items, mixed $other): int
{
    $sum = 0;
    foreach ($items as $v) {
        if ($v == '0') { ++$sum; }
    }
    foreach ($items as $v) {
        if ($v !== null && $other) { ++$sum; }
    }
    foreach ($items as $v) {
        if (in_array($v, ['x', 1])) { ++$sum; }
    }
    foreach ($items as $v) {
        if (in_array($v, [$other, 'x'], true)) { ++$sum; }
    }
    foreach ($items as $v) {
        if (isset($v, $other)) { ++$sum; }
    }
    foreach ($items as $v) {
        if ($v === false) { ++$sum; echo $sum; }
    }
    return $sum;
}
