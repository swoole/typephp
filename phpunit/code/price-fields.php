<?php
declare(strict_types=1);

function fieldPrices(array $rows): float
{
    $sum = 0.0;
    foreach ($rows as $row) {
        $sum += $row['price'] * $row['qty'] - ($row['discount'] ?? 0.0);
        $sum += ($row['price'] + $row['fee']) / $row['qty'];
        $sum += round($row['price'] * $row['qty'], 2);
        $sum += $row['price'] * $row['price'];
    }
    return $sum;
}

function otherPrices(array $rows, mixed $other, string $key, int $places): float
{
    $sum = 0.0;
    foreach ($rows as $row) {
        $sum += $row[$key] * $row['qty'];
        $sum += $row['price'] * $other['qty'];
        $sum += $row['price'] > 0.0 ? $row['fee'] : 0.0;
        $sum += round($row['price'], $places);
        $sum += round($row['price'], 2, PHP_ROUND_HALF_EVEN);
    }
    return $sum;
}
