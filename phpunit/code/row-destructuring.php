<?php
declare(strict_types=1);

function weightedItems(array $rows): int
{
    $sum = 0;
    foreach ($rows as $index => ['id' => $id, 'data' => [$qty, $name]]) {
        $sum += $index + $qty * $id - strlen($name);
    }
    return $sum;
}

function changedItems(array $rows): int
{
    $sum = 0;
    foreach ($rows as [$x, $y, $name]) {
        $sum += $x + $y;
        $sum += $x++ * $y;
        $sum += $x * $y + strlen(trim($name));
    }
    return $sum;
}
